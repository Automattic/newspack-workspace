<?php
/**
 * Newspack Popups Inserter
 *
 * @package Newspack
 */

defined( 'ABSPATH' ) || exit;

/**
 * Popups Inserter class.
 */
final class Newspack_Popups_Inserter {
	/**
	 * Handle for admin UI scripts.
	 */
	const ADMIN_SCRIPT_HANDLE = 'newspack-popups-admin-bar';

	/**
	 * The popup objects to display.
	 *
	 * @var array
	 */
	protected static $popups = [];

	/**
	 * Segments for displayed popups.
	 *
	 * @var array
	 */
	protected static $segments = [];

	/**
	 * Whether we've already inserted prompts into the content.
	 * If we've already inserted popups into the content, don't try to do it again.
	 *
	 * @var boolean
	 */
	public static $the_content_has_rendered = false;

	/**
	 * Whether we're exporting to Apple News.
	 *
	 * @var boolean
	 */
	private static $is_apple_news_exporting = false;

	/**
	 * Whether above-header prompts have already been rendered.
	 *
	 * @var boolean
	 */
	private static $header_template_part_has_rendered = false;

	/**
	 * Overlay prompts queued for rendering at wp_footer, keyed by popup ID. A
	 * popup that would otherwise be emitted from multiple injection points
	 * (singular content, archive header, block-theme header) only renders once.
	 * Queue order is the insertion order – callers that care about which
	 * overlay wins the single visible slot (i.e. segmentation specificity) must
	 * queue most-specific first.
	 *
	 * @var array<int|string, array<string, mixed>>
	 */
	private static $queued_overlays = [];

	/**
	 * How many overlays at the head of {@see $queued_overlays} were queued with
	 * `$first`. The next one goes after them, so placed overlays keep their
	 * order on the page.
	 *
	 * @var int
	 */
	private static $queued_first_count = 0;

	/**
	 * Prompts eligible for display in this request, before any per-post check.
	 * Null until queried.
	 *
	 * @var array|null
	 */
	private static $eligible_popups = null;

	/**
	 * Popup IDs whose scroll-trigger page-position marker has already been
	 * emitted inline this request. Parallel to {@see $queued_overlays} so the
	 * marker (which lives inside `.entry-content`, separate from the queued
	 * lightbox) also dedupes across multi-emission paths. The value is whether
	 * the marker was emitted while rendering the article, whose output a content
	 * gate may discard ({@see insert_overlay_markers_in_gated_content()}).
	 *
	 * @var array<int|string, bool>
	 */
	private static $emitted_markers = [];

	/**
	 * Content gate renders in progress, innermost last. The value is whether the
	 * render is for an article's teaser rather than for the gate itself.
	 *
	 * @var bool[]
	 */
	private static $gate_renders = [];

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_filter( 'the_content', [ $this, 'insert_popups_in_content' ], 1 );
		// Content gates replace the article with its teaser at priority 999.
		add_filter( 'the_content', [ __CLASS__, 'insert_overlay_markers_in_gated_content' ], 1000 );
		add_filter( 'newspack_gate_content', [ __CLASS__, 'start_gate_render' ], 1, 2 );
		add_filter( 'newspack_gate_content', [ __CLASS__, 'end_gate_render' ], PHP_INT_MAX );
		add_shortcode( 'newspack-popup', [ $this, 'popup_shortcode' ] );
		add_action( 'after_header', [ $this, 'insert_popups_after_header' ] ); // This is a Newspack theme hook. When used with other themes, popups won't be inserted on archive pages.
		add_action( 'wp_body_open', [ $this, 'insert_before_header' ] );
		add_filter( 'render_block_core/template-part', [ $this, 'insert_before_header_in_template_part' ], 10, 2 );
		add_action( 'after_archive_post', [ $this, 'insert_inline_prompt_in_archive_pages' ] );
		add_filter( 'render_block', [ $this, 'insert_inline_prompt_in_block_theme_archives' ], 10, 3 );
		add_action( 'wp_before_admin_bar_render', [ $this, 'add_preview_toggle' ] );

		// Flush queued overlay prompts at wp_footer. Echoing from a wp_footer
		// callback (with no surrounding container in the callback itself) lands
		// the markup as a direct child of <body>, which is what lets it escape
		// any ancestor stacking context that would otherwise trap its z-index.
		// Priority 0 runs *before* wp_enqueue_stored_styles (priority 1), which
		// snapshots and resets the block-supports style store. Overlay blocks are
		// rendered here via render_block(), which stores their layout/spacing CSS
		// in that store; rendering before the flush lets those inline styles
		// (e.g. a Row block's `justify-content: space-between`) reach the page
		// (NPPM-2897). It is still well before wp_print_footer_scripts (priority
		// 20), so any asset an overlay's content enqueues at render time also
		// makes it into the page's footer scripts.
		add_action( 'wp_footer', [ __CLASS__, 'print_queued_overlays' ], 0 );

		// Always enqueue scripts, since this plugin's scripts are handling pageview sending via GTAG.
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_scripts' ] );
		add_action( 'apple_news_do_fetch_exporter', [ __CLASS__, 'apple_news_do_fetch_exporter' ] );
		add_filter( 'newspack_popups_assess_has_disabled_popups', [ __CLASS__, 'disable_prompts' ] );

		// These hooks are fired before and after rendering posts in the Homepage Posts block.
		// By removing the the_content filter before rendering, we avoid incorrectly injecting popup content into excerpts in the block.
		add_action(
			'newspack_blocks_homepage_posts_before_render',
			function() {
				remove_filter( 'the_content', [ $this, 'insert_popups_in_content' ], 1 );
			}
		);

		add_action(
			'newspack_blocks_homepage_posts_after_render',
			function() {
				add_filter( 'the_content', [ $this, 'insert_popups_in_content' ], 1 );
			}
		);
	}

	/**
	 * Disable prompts for specific conditions.
	 *
	 * @param bool $disabled Whether prompts are disabled.
	 * @return bool Whether prompts are disabled.
	 */
	public static function disable_prompts( $disabled ) {
		// If the post has been set to disable prompts.
		if ( get_post_meta( get_the_ID(), 'newspack_popups_has_disabled_popups', true ) ) {
			return true;
		}

		// The suppress filter used to be named 'newspack_newsletters_assess_has_disabled_popups'.
		// Maintain that filter for backwards compatibility.
		if ( apply_filters( 'newspack_newsletters_assess_has_disabled_popups', false ) ) {
			return true;
		}

		// If exporting to Apple News.
		if ( self::$is_apple_news_exporting ) {
			return true;
		}

		// Never output prompts in feeds. Their markup and scripts can't work in a feed
		// reader or a syndication partner's app. Automatically inserted prompts are
		// already skipped on feeds by the `is_singular()` check in
		// insert_popups_in_content(), but prompts placed with the Prompt or Custom
		// Placement block, or the shortcode, are not, so they are excluded here.
		if ( is_feed() ) {
			return true;
		}
		return $disabled;
	}

	/**
	 * Get the prompts eligible for display, queried once per request.
	 *
	 * Kept apart from the cache of {@see popups_for_post()}, which can't hold an
	 * empty result: whether a prompt is disabled depends on the current post, so on
	 * an archive the answer for one post must not stand for the rest.
	 *
	 * @param bool            $include_unpublished Whether to include unpublished prompts.
	 * @param int|string|bool $campaign_id        Campaign to limit the prompts to, or false for all.
	 * @return array Popup objects.
	 */
	private static function get_eligible_popups( $include_unpublished, $campaign_id ) {
		if ( null !== self::$eligible_popups ) {
			return self::$eligible_popups;
		}
		$popups = Newspack_Popups_Model::retrieve_eligible_popups( $include_unpublished, $campaign_id );
		if ( ! defined( 'IS_TEST_ENV' ) || ! IS_TEST_ENV ) {
			self::$eligible_popups = $popups;
		}
		return $popups;
	}

	/**
	 * Retrieve the appropriate popups for the current post.
	 *
	 * @return array Popup objects.
	 */
	public static function popups_for_post() {
		if ( ! empty( self::$popups ) ) {
			return self::$popups;
		}

		// Get the previewed popup and return early.
		if ( Newspack_Popups::previewed_popup_id() ) {
			$preview_popup = Newspack_Popups_Model::retrieve_preview_popup( Newspack_Popups::previewed_popup_id() );
			return $preview_popup ? [ $preview_popup ] : [];
		}
		if ( Newspack_Popups::preset_popup_id() ) {
			$preset_popup = Newspack_Popups_Presets::retrieve_preset_popup( Newspack_Popups::preset_popup_id() );
			return $preset_popup ? [ $preset_popup ] : [];
		}

		$is_disabled_for_page = self::assess_has_disabled_popups();

		$view_as_spec        = Newspack_Popups_View_As::parse_view_as();
		$campaign_id         = isset( $view_as_spec['campaign'] ) ? $view_as_spec['campaign'] : false;
		$include_unpublished = isset( $view_as_spec['show_unpublished'] ) && 'true' === $view_as_spec['show_unpublished'] ? true : false;

		// Retrieve all prompts eligible for display.
		$popups_to_maybe_display = self::get_eligible_popups( $include_unpublished, $campaign_id );
		$popups_to_display       = array_filter(
			$popups_to_maybe_display,
			function( $popup ) use ( $is_disabled_for_page ) {
				// Only a prompt that opted in can be exempt, so the rest skip the per-prompt check.
				if ( $is_disabled_for_page && ( empty( $popup['options']['show_on_gated_views'] ) || self::assess_has_disabled_popups( $popup ) ) ) {
					return false;
				}
				return self::should_display( $popup, true );
			}
		);

		// Cache results so we don't have to query again.
		if ( ! defined( 'IS_TEST_ENV' ) || ! IS_TEST_ENV ) {
			self::$popups = $popups_to_display;
		}

		return $popups_to_display;
	}

	/**
	 * Some blocks should never have a prompt right after them. For example, a prompt right after a subheading
	 * (header block) would not look good.
	 *
	 * @param object $block A block.
	 */
	private static function can_block_be_followed_by_prompt( $block ) {
		if (
			in_array(
				$block['blockName'],
				[
					// A prompt may not appear right after a heading block.
					'core/heading',
				]
			) ) {
			return false;
		}
		if (
			// A prompt may not appear after a floated image block, because it
			// will mess up the layout then.
			'core/image' === $block['blockName']
			&& isset( $block['attrs']['align'] )
			&& in_array( $block['attrs']['align'], [ 'left', 'right' ] )
		) {
			return false;
		}
		return true;
	}

	/**
	 * Convert blocks containing classic (legacy) content into regular blocks.
	 *
	 * @param array $blocks Array of blocks, some of which might be classic content.
	 */
	private static function convert_classic_blocks( $blocks ) {
		return array_reduce(
			$blocks,
			function( $blocks, $block ) {
				$is_classic_block = null === $block['blockName'] || 'core/freeform' === $block['blockName']; // Classic content results in a block without a block name.
				$is_empty         = empty( trim( $block['innerHTML'] ) );
				if ( $is_classic_block && ! $is_empty ) {
					$classic_content = force_balance_tags( wpautop( $block['innerHTML'] ) ); // Ensure we have paragraph tags and valid HTML.
					$dom             = new DomDocument();
					libxml_use_internal_errors( true );
					$dom->loadHTML( '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />' . htmlspecialchars_decode( htmlentities( mb_convert_encoding( $classic_content, 'UTF-8', get_bloginfo( 'charset' ) ) ) ) );
					$dom_body = $dom->getElementsByTagName( 'body' );
					if ( 0 < $dom_body->length ) {
						$dom_body_elements = $dom_body->item( 0 )->childNodes;
						foreach ( $dom_body_elements as $index => $entry ) {
							$block_html = $dom->saveHtml( $entry );
							$block_name = 'core/html';
							if ( 1 === preg_match( '/^<h\d>.*<\/h\d>$/', $block_html ) ) {
								$block_name = 'core/heading';
							}
							$blocks[] = [
								'blockName'    => $block_name,
								'attrs'        => [],
								'innerBlocks'  => [],
								'innerHTML'    => $block_html,
								'innerContent' => [
									$block_html,
								],
							];
						}
					}
				} else {
					$blocks[] = $block;
				}
				return $blocks;
			},
			[]
		);
	}

	/**
	 * Get content from a given block's inner blocks, and recursively from those blocks' inner blocks.
	 *
	 * @param object $block A block.
	 *
	 * @return string The block's inner content.
	 */
	public static function get_inner_block_content( $block ) {
		$inner_block_content = '';

		if ( 0 < count( $block['innerBlocks'] ) ) {
			foreach ( $block['innerBlocks'] as $inner_block ) {
				$inner_block_content .= $inner_block['innerHTML'];

				// Recursively get content from nested inner blocks.
				if ( 0 < count( $inner_block['innerBlocks'] ) ) {
					$inner_block_content .= self::get_inner_block_content( $inner_block );
				}
			}
		}

		return $inner_block_content;
	}

	/**
	 * Blocks whose inner-block text counts towards a prompt's position.
	 *
	 * The cursor that walks towards a prompt's target position and the `$total_length`
	 * it aims at have disagreed since #807, which pointed the total at
	 * self::get_block_content() — inner-block text included, for every block — and left
	 * the cursor reading each block's own innerHTML. A block holding its text in inner
	 * blocks therefore inflates the target while contributing nothing towards reaching
	 * it, and the prompt lands late. See NPPM-596.
	 *
	 * These three names are the blocks where that asymmetry is a regression rather than
	 * a standing gap, because Gutenberg moved text they had held themselves:
	 *
	 * - `core/list`    WP 6.1 — items became `core/list-item` inner blocks.
	 * - `core/quote`   WP 6.1 — quoted prose became `core/paragraph` inner blocks.
	 * - `core/gallery` WP 5.9 — captions moved into `core/image` inner blocks.
	 *
	 * Gallery is the one whose dates do not line up with its symptom: its captions moved
	 * a month before #807, while both sides still read innerHTML, so it left numerator
	 * and denominator together and nothing shifted until #807 separated them.
	 *
	 * Every other block whose text lives in inner blocks stays out, whatever its history
	 * — `core/media-text`, `core/buttons`, `core/details` (whose body stays collapsed
	 * until the reader opens it), and the layout containers `core/group` /
	 * `core/columns` / `core/cover`. The test is impact, not provenance: counting them
	 * would move prompts on existing content rather than restore them, which is why
	 * https://github.com/Automattic/newspack-popups/pull/855 was reverted a day after it
	 * shipped. NPPM-3013 tracks that as a product decision rather than an oversight.
	 *
	 * @var string[]
	 */
	const INNER_TEXT_BLOCKS = [ 'core/list', 'core/quote', 'core/gallery' ];

	/**
	 * Resolve which blocks contribute inner-block text, once per render.
	 *
	 * Deliberately not called per block: the cursor has to sum a single consistent set
	 * across a post, and resolving it once makes that structural rather than a rule an
	 * integrator has to know.
	 *
	 * @return string[] Block names whose inner text the cursor counts.
	 */
	public static function get_inner_text_blocks() {
		/**
		 * Filters the blocks whose inner-block text counts towards a prompt's position.
		 *
		 * Returning an empty array puts the cursor back exactly where it was before
		 * NPPM-596, for a site that tuned its prompt percentages against the old
		 * calculation and would rather keep its prompts where they sit than re-tune.
		 * Note that this restores the old asymmetry rather than a symmetric count:
		 * `$total_length` goes on counting inner-block text for every block either way,
		 * so an emptied list returns the drift, it does not remove it.
		 *
		 * Adding names is the other half of the contract. Adding `core/group` or
		 * `core/columns` makes the cursor agree with `$total_length` for containers too,
		 * which is the behaviour #855 shipped fleet-wide and had to revert — available
		 * per site, where a publisher can choose it.
		 *
		 * @param string[] $inner_text_blocks Block names whose inner text is counted.
		 */
		$inner_text_blocks = apply_filters( 'newspack_popups_prompt_position_inner_text_blocks', self::INNER_TEXT_BLOCKS );

		// Filters are untyped: a non-array return must not fatal the front end.
		return is_array( $inner_text_blocks ) ? $inner_text_blocks : [];
	}

	/**
	 * Get the length of a block, as counted by the prompt insertion cursor.
	 *
	 * No text is counted twice, and the reason is a property of the parser rather than
	 * of any one block: parse_blocks() partitions markup, so a parent's innerHTML holds
	 * only the chunks that are not inner blocks and can never contain an inner block's
	 * content. Do not reach for "the innerHTML is empty" as the test — a modern quote
	 * keeps its `<cite>` there, and a modern gallery its own `<figcaption>`.
	 *
	 * @param array    $block             A block, as returned by parse_blocks().
	 * @param string[] $inner_text_blocks Block names whose inner text is counted,
	 *                                    from self::get_inner_text_blocks().
	 *
	 * @return int The block's length, in stripped-of-tags bytes.
	 */
	public static function get_block_length( $block, $inner_text_blocks ) {
		$block_content = $block['innerHTML'];

		if ( in_array( $block['blockName'], $inner_text_blocks, true ) ) {
			$block_content .= self::get_inner_block_content( $block );
		}

		return strlen( wp_strip_all_tags( $block_content ) );
	}

	/**
	 * Get content from given block, including content from the block's inner blocks, if any.
	 *
	 * @param object $block A block.
	 *
	 * @return string The block's content.
	 */
	public static function get_block_content( $block ) {
		$is_classic_block = null === $block['blockName'] || 'core/freeform' === $block['blockName']; // Classic block doesn't have a block name.
		$block_content    = $is_classic_block ? force_balance_tags( wpautop( $block['innerHTML'] ) ) : $block['innerHTML'];
		$block_content   .= self::get_inner_block_content( $block );

		return $block_content;
	}

	/**
	 * Sort overlay prompts so that segment-assigned ones appear first, ordered by
	 * ascending segment count (i.e., decreasing specificity). Overlays with no
	 * segments assigned appear last.
	 *
	 * Ensures segment-specific overlays claim the single visible overlay slot before
	 * unsegmented "show to everyone" overlays, since only one overlay can be displayed
	 * at a time and the first eligible one in the DOM wins.
	 *
	 * Within a segment tier, overlays keep the order they arrive in, newest first,
	 * except that every version of a running A/B test takes the place of the
	 * oldest version in that tier. Otherwise version B, a copy made when the test
	 * starts, would outrank an overlay published between the two versions while
	 * version A lost to it, and only A's readers would see the other overlay.
	 * Ranking the versions together means another overlay beats both or neither,
	 * but only for versions sorted in the same call and tier. Versions with
	 * different segment counts, or different trigger types (time-triggered
	 * overlays are sorted with the header markup, others with the page content,
	 * or after the header on archives), are ranked apart and can still be split.
	 * A version only carries `ab_test_id` while A/B testing is on and its test is
	 * running, so with the feature off, overlays in a tier stay newest first.
	 *
	 * @param array $overlays Array of overlay popup objects, newest first.
	 * @return array Sorted array, segment-assigned overlays first by ascending segment count.
	 */
	private static function sort_overlays_by_specificity( array $overlays ): array {
		$overlays = array_values( $overlays );
		$tiers    = array_map(
			function( $overlay ) {
				$count = isset( $overlay['segments'] ) && is_array( $overlay['segments'] ) ? count( $overlay['segments'] ) : 0;
				// Map zero-segment overlays to PHP_INT_MAX so they sort last.
				return 0 === $count ? PHP_INT_MAX : $count;
			},
			$overlays
		);

		// The oldest version is the last one in the incoming order, so each
		// version takes the position of its test's last-listed version in its tier.
		$test_positions = [];
		foreach ( $overlays as $index => $overlay ) {
			if ( ! empty( $overlay['ab_test_id'] ) ) {
				$test_positions[ $tiers[ $index ] . '|' . $overlay['ab_test_id'] ] = $index;
			}
		}

		$keys = [];
		foreach ( $overlays as $index => $overlay ) {
			$group_key = empty( $overlay['ab_test_id'] ) ? null : $tiers[ $index ] . '|' . $overlay['ab_test_id'];
			$keys[]    = [ $tiers[ $index ], null === $group_key ? $index : $test_positions[ $group_key ], $index ];
		}

		$order = array_keys( $overlays );
		usort(
			$order,
			function( $a, $b ) use ( $keys ) {
				return $keys[ $a ] <=> $keys[ $b ];
			}
		);
		return array_map(
			function( $index ) use ( $overlays ) {
				return $overlays[ $index ];
			},
			$order
		);
	}

	/**
	 * Insert popups in a post content.
	 *
	 * @param string $content The post content.
	 * @param array  $popups Array of popup objects.
	 */
	public static function insert_popups_in_post_content( $content, $popups ) {
		// For certain types of blocks, their innerHTML is not a good representation of the length of their content.
		// For example, slideshows may have an arbitrary amount of slide content, but only show one slide at a time.
		// For these blocks, let's ignore their length for purposes of inserting prompts.
		$length_ignored_blocks = [ 'jetpack/slideshow', 'newspack-blocks/carousel', 'newspack-popups/single-prompt' ];

		$parsed_blocks = self::convert_classic_blocks( parse_blocks( $content ) );

		// List of blocks that require innerHTML to render content.
		$blocks_to_skip_empty = [
			'core/paragraph',
			'core/heading',
			'core/list',
			'core/quote',
			'core/html',
			'core/freeform',
		];
		$parsed_blocks        = array_values( // array_values will reindex the array.
			// Filter out empty blocks.
			array_filter(
				$parsed_blocks,
				function( $block ) use ( $blocks_to_skip_empty ) {
					$null_block_name     = null === $block['blockName'];
					$is_skip_empty_block = in_array( $block['blockName'], $blocks_to_skip_empty, true );
					$is_empty            = empty( trim( $block['innerHTML'] ) );
					return ! ( $is_empty && ( $null_block_name || $is_skip_empty_block ) );
				}
			)
		);

		$block_index            = 0;
		$grouped_blocks_indexes = [];
		$max_index              = count( $parsed_blocks );

		$parsed_blocks_groups = array_reduce(
			$parsed_blocks,
			function ( $block_groups, $block ) use ( &$block_index, $parsed_blocks, $max_index, &$grouped_blocks_indexes ) {
				$next_index = $block_index;

				// If we've already included this block in a previous group, bail early to avoid content duplication.
				if ( in_array( $next_index, $grouped_blocks_indexes, true ) ) {
					$block_index++;
					return $block_groups;
				}

				// Create a group of blocks that can be followed by a prompt.
				$next_block     = $block;
				$group_blocks   = [];
				$index_in_group = 0;

				// Insert any following blocks, which can't be followed by a prompt.
				while ( $next_index < $max_index && ! self::can_block_be_followed_by_prompt( $next_block ) ) {
					$next_block               = $parsed_blocks[ $next_index ];
					$group_blocks[]           = $next_block;
					$grouped_blocks_indexes[] = $next_index;
					$next_index++;
					$index_in_group++;
				}
				// Always insert the initial block in the group (if the index in group was not incremented, this is the initial block).
				if ( 0 === $index_in_group ) {
					$group_blocks[]           = $next_block;
					$grouped_blocks_indexes[] = $next_index;
				}

				$block_groups[] = $group_blocks;

				$block_index++;
				return $block_groups;
			},
			[]
		);
		$total_length         = 0;

		// Compute the total length of the content.
		foreach ( $parsed_blocks as $block ) {
			if ( in_array( $block['blockName'], $length_ignored_blocks ) ) {
				// Give length-ignored blocks a length of 1 so that prompts at 0% can still be inserted before them.
				$total_length++;
			} else {
				$block_content = self::get_block_content( $block );
				$total_length += strlen( wp_strip_all_tags( $block_content ) );
			}
		}

		// 1. Separate prompts into inline and overlay.
		$inline_popups  = [];
		$overlay_popups = [];
		foreach ( $popups as $popup ) {
			if ( Newspack_Popups_Model::is_inline( $popup ) ) {
				$percentage                = intval( $popup['options']['trigger_scroll_progress'] ) / 100;
				$blocks_before_prompt      = intval( $popup['options']['trigger_blocks_count'] );
				$popup['precise_position'] = 'blocks_count' === $popup['options']['trigger_type'] ? $blocks_before_prompt : $total_length * $percentage;
				$popup['is_inserted']      = false;
				$inline_popups[]           = $popup;
			} elseif ( Newspack_Popups_Model::is_overlay( $popup ) ) {
				$overlay_popups[] = $popup;
			}
		}

		// Return early if there are no popups to insert. This can happen if e.g. the only popup is an above header one.
		if ( empty( $inline_popups ) && empty( $overlay_popups ) ) {
			return $content;
		}

		// 2. Iterate over all blocks and insert inline prompts.
		$pos               = 0;
		$output            = '';
		$inner_text_blocks = self::get_inner_text_blocks();

		foreach ( $parsed_blocks_groups as $block_index => $block_group ) {
			// Compute the length of the blocks in the group.
			foreach ( $block_group as $block ) {
				if ( in_array( $block['blockName'], $length_ignored_blocks ) ) {
					// Give length-ignored blocks a length of 1 so that prompts at 0% can still be inserted before them.
					$pos++;
				} else {
					$pos += self::get_block_length( $block, $inner_text_blocks );
				}
			}

			// Inject prompts before the group.
			foreach ( $inline_popups as &$inline_popup ) {
				if ( $inline_popup['is_inserted'] ) {
					// Skip if already inserted.
					continue;
				}

				$position          = $inline_popup['precise_position'];
				$trigger_type      = $inline_popup['options']['trigger_type'];
				$insert_at_zero    = 0 === $position; // If the position is 0, the prompt should always appear first.
				$insert_for_scroll = 'blocks_count' !== $trigger_type && $pos > $position;
				$insert_for_blocks = 'blocks_count' === $trigger_type && $block_index >= $position;

				if ( $insert_at_zero || $insert_for_scroll || $insert_for_blocks ) {
					$output                     .= '<!-- wp:shortcode -->[newspack-popup id="' . $inline_popup['id'] . '"]<!-- /wp:shortcode -->';
					$inline_popup['is_inserted'] = true;
				}
			}

			// Render blocks from the block group.
			foreach ( $block_group as $block ) {
				$output .= serialize_block( $block );
			}
		}

		// 3. Insert any remaining inline prompts at the end.
		foreach ( $inline_popups as &$inline_popup ) {
			if ( ! $inline_popup['is_inserted'] ) {
				$output                     .= '<!-- wp:shortcode -->[newspack-popup id="' . $inline_popup['id'] . '"]<!-- /wp:shortcode -->';
				$inline_popup['is_inserted'] = true;
			}
		}

		// 4. Queue overlay prompts for footer rendering, most-specific first so
		// it wins the single visible slot (the client-side reveal walks prompts
		// in DOM order and picks the first that passes segment + frequency
		// gates). Scroll-triggered overlays carry a page-position marker which
		// must remain inline in `.entry-content` – its percentage `top` resolves
		// against the article column and drives the IntersectionObserver that
		// reveals the lightbox. Wrap the marker in a wp:html block so any
		// downstream block-parser pass over the_content output leaves it alone.
		foreach ( self::sort_overlays_by_specificity( $overlay_popups ) as $overlay_popup ) {
			self::queue_overlay( $overlay_popup );
			$marker = self::emit_position_marker_inline( $overlay_popup );
			if ( '' !== $marker ) {
				$output = '<!-- wp:html -->' . $marker . '<!-- /wp:html -->' . $output;
			}
		}
		return $output;
	}

	/**
	 * Whether the given post is being restricted by Woo Memberships.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return bool
	 */
	private static function is_memberships_restricted( $post_id = null ) {
		if ( ! function_exists( 'wc_memberships_is_post_content_restricted' ) ) {
			return false;
		}
		if ( ! $post_id ) {
			$post_id = get_the_ID();
		}
		if ( ! \wc_memberships_is_post_content_restricted( $post_id ) ) {
			return false;
		}
		$is_restricted = ! is_user_logged_in() || ! current_user_can( 'wc_memberships_view_restricted_post_content', $post_id ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
		// Detect Content Gate Metering.
		if ( $is_restricted && method_exists( 'Newspack\Metering', 'is_metering' ) ) {
			$is_restricted = ! \Newspack\Metering::is_metering();
		}
		return $is_restricted;
	}

	/**
	 * Process popups and insert into post and page content if needed.
	 *
	 * @param string $content The content of the post.
	 */
	public static function insert_popups_in_content( $content = '' ) {
		$post = get_post();

		if ( ! $post ) {
			return $content;
		}

		$filtered_content = explode( "\n", self::get_validation_content( $content ) );
		$post_content     = explode( "\n", ltrim( $post->post_content ) );
		if (
			// If prompts are disabled for this post.
			self::assess_has_disabled_popups()
			// Avoid duplicate execution.
			|| true === self::$the_content_has_rendered
			// Not Frontend.
			|| is_admin()
			// Content is empty.
			|| empty( trim( $content ) )
			// No popup insertion in archive pages - there's another method for that.
			|| ! is_singular()
			// If not in the loop, ignore.
			|| ! in_the_loop()
			// Don't inject inline popups on paywalled posts.
			// It doesn't make sense with a paywall message and also causes an infinite loop.
			|| self::is_memberships_restricted()
			// At filter priority 1, $content should be the same as the unfiltered post_content. This guards against inserting in other content such as featured image captions/descriptions.
			|| ( ! empty( $filtered_content ) && ! empty( $post_content ) && $filtered_content[0] !== $post_content[0] )
		) {
			return $content;
		}

		// If any popups are inserted using a shortcode, skip them - no need to duplicate.
		$shortcoded_popups_ids = self::get_shortcoded_popups_ids( get_the_content() );
		$popups                = array_filter(
			self::popups_for_post(),
			function ( $popup ) use ( $shortcoded_popups_ids ) {
				return ! in_array( $popup['id'], $shortcoded_popups_ids ) && Newspack_Popups_Model::should_be_inserted_in_page_content( $popup );
			}
		);

		if ( empty( $popups ) ) {
			return $content;
		}

		$content_with_popups = self::insert_popups_in_post_content(
			$content,
			$popups
		);

		self::$the_content_has_rendered = true;
		return $content_with_popups;
	}

	/**
	 * Queue archive-page overlay prompts (Newspack classic theme `after_header`
	 * hook). The actual lightbox markup is emitted later from
	 * {@see print_queued_overlays()}; the scroll-trigger page-position marker
	 * is emitted inline here so its `top` percentage resolves against the
	 * archive's content container rather than against `<body>`.
	 */
	public static function insert_popups_after_header() {
		/* Posts and pages are covered by the_content hook */
		if ( is_singular() ) {
			return;
		}
		$popups = array_filter(
			self::popups_for_post(),
			function ( $popup ) {
				return Newspack_Popups_Model::should_be_inserted_in_page_content( $popup ) && Newspack_Popups_Model::is_overlay( $popup );
			}
		);
		foreach ( self::sort_overlays_by_specificity( array_values( $popups ) ) as $popup ) {
			self::queue_overlay( $popup );
			echo self::emit_position_marker_inline( $popup ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Queue an overlay popup for rendering at wp_footer.
	 *
	 * Overlays are deduped by popup ID, so the same overlay reached from
	 * multiple injection points (singular content + above-header, archive
	 * header, etc.) only renders once. Insertion order is preserved – callers
	 * that care about specificity (the most-specific overlay winning the
	 * single visible slot) must queue most-specific first, or pass $first.
	 *
	 * @param array<string, mixed> $popup Popup data as returned by Newspack_Popups_Model.
	 * @param bool                 $first Queue ahead of every overlay not itself queued with $first.
	 */
	private static function queue_overlay( array $popup, bool $first = false ): void {
		if ( empty( $popup['id'] ) ) {
			return;
		}
		$id = $popup['id'];
		if ( isset( self::$queued_overlays[ $id ] ) ) {
			return;
		}
		if ( $first ) {
			self::$queued_overlays = array_slice( self::$queued_overlays, 0, self::$queued_first_count, true )
				+ [ $id => $popup ]
				+ array_slice( self::$queued_overlays, self::$queued_first_count, null, true );
			++self::$queued_first_count;
		} else {
			self::$queued_overlays[ $id ] = $popup;
		}
	}

	/**
	 * Return the inline page-position marker markup for a popup, deduped by ID
	 * across multiple emission paths so a single popup never produces duplicate
	 * marker DOM nodes (which would break `document.getElementById` lookups in
	 * the front-end reveal JS). Returns raw marker HTML; callers that emit into
	 * a context where the result may be re-parsed by the block parser
	 * (`the_content` output) are responsible for wrapping it in a `wp:html`
	 * block themselves. Returns the empty string for non-scroll-triggered
	 * popups and for popups whose marker has already been emitted this request.
	 *
	 * @param array<string, mixed> $popup Popup data as returned by Newspack_Popups_Model.
	 * @return string Raw marker HTML, or '' when no marker should be emitted.
	 */
	private static function emit_position_marker_inline( array $popup ): string {
		if ( empty( $popup['id'] ) || isset( self::$emitted_markers[ $popup['id'] ] ) ) {
			return '';
		}
		$marker = Newspack_Popups_Model::generate_position_marker( $popup );
		if ( '' === $marker ) {
			return '';
		}
		// The gate builds its teaser by rendering the article with its own filter, before `the_content` runs.
		self::$emitted_markers[ $popup['id'] ] = doing_filter( 'the_content' ) || doing_filter( 'newspack_gate_content' );
		return $marker;
	}

	/**
	 * Record that a content gate started rendering content.
	 *
	 * @param string       $content The content.
	 * @param WP_Post|null $post    The article, when rendering its teaser.
	 * @return string
	 */
	public static function start_gate_render( $content, $post = null ) {
		self::$gate_renders[] = null !== $post;
		return $content;
	}

	/**
	 * Record that a content gate finished rendering content.
	 *
	 * @param string $content The content.
	 * @return string
	 */
	public static function end_gate_render( $content ) {
		array_pop( self::$gate_renders );
		return $content;
	}

	/**
	 * Queue the overlays that belong to the page content and show on gated views,
	 * and put the page-position markers into the gated article.
	 *
	 * {@see insert_popups_in_content()} can't do this on a gated view: it runs on the
	 * original content, which the gate discards along with anything inserted in it.
	 * That includes the marker of an overlay placed by hand in the withheld part of
	 * the article, so the marker of every overlay queued so far is checked. Without
	 * its marker, a scroll-triggered overlay is never revealed.
	 *
	 * Prompts placed in article content are not inserted, because their position is
	 * relative to an article the reader can't see.
	 *
	 * @param string $content The teaser, on a gated view.
	 * @return string
	 */
	public static function insert_overlay_markers_in_gated_content( $content ) {
		if (
			is_admin()
			|| ! is_singular()
			|| ! in_the_loop()
			// Not the article itself, but e.g. a post listed within it.
			|| get_the_ID() !== get_queried_object_id()
			|| ! self::assess_has_disabled_popups()
		) {
			return $content;
		}

		$overlays = array_filter(
			self::popups_for_post(),
			function( $popup ) {
				return Newspack_Popups_Model::is_overlay( $popup )
					&& Newspack_Popups_Model::should_be_inserted_in_page_content( $popup )
					// A previewed prompt is returned without this check.
					&& ! self::assess_has_disabled_popups( $popup );
			}
		);
		foreach ( self::sort_overlays_by_specificity( $overlays ) as $overlay ) {
			self::queue_overlay( $overlay );
		}

		$added = '';
		foreach ( self::$queued_overlays as $id => $overlay ) {
			$is_marker_outside_article = isset( self::$emitted_markers[ $id ] ) && ! self::$emitted_markers[ $id ];
			// Matched by ID, because sanitizing the teaser can rewrite the rest of the markup.
			$is_marker_in_teaser = str_contains( $content, 'id="page-position-marker_' . Newspack_Popups_Model::canonize_popup_id( $id ) . '"' );
			if ( $is_marker_outside_article || $is_marker_in_teaser ) {
				continue;
			}
			$marker = Newspack_Popups_Model::generate_position_marker( $overlay );
			if ( '' !== $marker ) {
				self::$emitted_markers[ $id ] = true;
				$added                       .= $marker;
			}
		}
		return $added . $content;
	}

	/**
	 * Flush queued overlay popups via wp_footer. With no surrounding container
	 * in the callback, the markup lands as a direct child of `<body>` – escaping
	 * any ancestor stacking context (a transformed/scaled wrapper, a sticky ad
	 * container, an element with `isolation: isolate`, etc.) that would
	 * otherwise trap the lightbox's z-index below sibling content. Inline
	 * popups remain inline; only the overlay-typed placements are portaled.
	 * The scroll-trigger page-position marker stays inline at the content
	 * position (see {@see emit_position_marker_inline()}).
	 */
	public static function print_queued_overlays(): void {
		if ( empty( self::$queued_overlays ) ) {
			return;
		}
		foreach ( self::$queued_overlays as $popup ) {
			echo Newspack_Popups_Model::generate_popup( $popup, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		// Drain both maps so a subsequent re-queue in the same request (e.g. a
		// manual `apply_filters( 'the_content', ... )` after the footer flush)
		// can re-emit the overlay *and* its inline scroll marker. Resetting the
		// overlay queue alone would suppress the marker on the second pass, and
		// `segmentation.js` would then have no `#page-position-marker_*` to
		// observe – a scroll-triggered overlay that never reveals.
		self::$queued_overlays    = [];
		self::$queued_first_count = 0;
		self::$emitted_markers    = [];
	}

	/**
	 * Get the combined markup for all above-header prompts: overlays (sorted by specificity)
	 * first, then inline prompts in their original order.
	 *
	 * @return string HTML markup, or empty string if there are no above-header prompts.
	 */
	private static function get_before_header_markup() {
		$before_header_popups = array_filter( self::popups_for_post(), [ 'Newspack_Popups_Model', 'should_be_inserted_above_page_header' ] );
		if ( empty( $before_header_popups ) ) {
			return '';
		}

		// Sort only the overlay subset by specificity – above-header inline prompts are
		// not subject to the single visible overlay slot constraint and are left in their
		// original order. Overlay lightboxes are queued for footer rendering (escaping
		// nested stacking contexts); the scroll-trigger marker is prepended inline so
		// its `top` percentage still resolves against the header/post container. Inline
		// (non-overlay) above-header prompts continue to be emitted inline here.
		$overlay_popups = self::sort_overlays_by_specificity(
			array_values( array_filter( $before_header_popups, [ 'Newspack_Popups_Model', 'is_overlay' ] ) )
		);
		$markers        = '';
		foreach ( $overlay_popups as $popup ) {
			self::queue_overlay( $popup );
			$markers .= self::emit_position_marker_inline( $popup );
		}

		$inline_popups = array_values(
			array_filter(
				$before_header_popups,
				function( $popup ) {
					return ! Newspack_Popups_Model::is_overlay( $popup );
				}
			)
		);

		$markup = $markers;
		foreach ( $inline_popups as $popup ) {
			$markup .= Newspack_Popups_Model::generate_popup( $popup );
		}
		return $markup;
	}

	/**
	 * Insert popups markup before header (classic themes via wp_body_open).
	 */
	public static function insert_before_header() {
		// In block themes, prompts are inserted via the header template-part render filter.
		if ( Newspack_Popups_Model::is_block_theme() ) {
			return;
		}

		$markup = self::get_before_header_markup();
		if ( empty( $markup ) ) {
			return;
		}

		echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Insert popups markup before the header template part in block themes.
	 *
	 * @param string $block_content The rendered block content.
	 * @param array  $block         The full block.
	 * @return string Rendered content with campaign markup prepended when applicable.
	 */
	public static function insert_before_header_in_template_part( $block_content, $block ) {
		if ( ! Newspack_Popups_Model::is_block_theme() || is_admin() || self::$header_template_part_has_rendered ) {
			return $block_content;
		}

		if ( ! self::is_header_template_part_block( $block ) ) {
			return $block_content;
		}

		// Set the guard before generating markup to prevent it running again before finishing.
		self::$header_template_part_has_rendered = true;

		$markup = self::get_before_header_markup();
		if ( empty( $markup ) ) {
			return $block_content;
		}

		return $markup . $block_content;
	}

	/**
	 * Whether a template-part block appears to be a header template part.
	 *
	 * Some themes use custom header slugs (for example "header-post"), and in some
	 * contexts area metadata is missing. Use progressively looser checks.
	 *
	 * @param array $block Parsed block data.
	 * @return boolean True if this block is likely a header template part.
	 */
	private static function is_header_template_part_block( $block ) {
		if ( empty( $block['blockName'] ) || 'core/template-part' !== $block['blockName'] ) {
			return false;
		}

		$attrs = isset( $block['attrs'] ) ? $block['attrs'] : [];

		// Most reliable signal when present.
		if ( isset( $attrs['area'] ) && 'header' === $attrs['area'] ) {
			return true;
		}

		// Many themes use non-exact slugs such as "header-post" or "site-header".
		if ( isset( $attrs['slug'] ) && preg_match( '/(^|[-_])header([-_]|$)/', $attrs['slug'] ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Insert popup after posts in archive pages. Called in the custom hook after_archive_post
	 * The hook is add inside the posts loop in the archive template.
	 *
	 * @param integer $post_count order of the post in the posts loop.
	 * @return void
	 */
	public static function insert_inline_prompt_in_archive_pages( $post_count ) {
		echo self::get_inline_prompt_html_for_archive_pages( $post_count, 'article', null, 'class="entry"' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Get the HTML for an inline prompt on archive pages.
	 *
	 * @param integer $post_count      Order of the post in the posts loop.
	 * @param string  $tag             Wrapper element tag name. Defaults to 'article'.
	 * @param array   $archives_popups Pre-filtered list of archive popups. If null, popups_for_post() is filtered internally.
	 * @param string  $attrs           Optional HTML attributes string for the wrapper element (e.g. 'class="entry"').
	 * @param integer $total_posts     Number of posts on the page. Defaults to the main query's, which a page that lists its posts another way may not match.
	 * @return string HTML output, or empty string.
	 */
	public static function get_inline_prompt_html_for_archive_pages( $post_count, $tag = 'article', $archives_popups = null, $attrs = '', $total_posts = null ) {
		global $wp_query;
		$total_posts = $total_posts ?? $wp_query->post_count;

		if ( null === $archives_popups ) {
			$archives_popups = array_filter( self::popups_for_post(), [ 'Newspack_Popups_Model', 'should_be_inserted_in_archive_pages' ] );
		}
		$output = '';
		foreach ( $archives_popups as $popup ) {
			$page_types = $popup['options']['archive_page_types'];
			if ( ( is_home() && ! in_array( 'home', $page_types ) )
				|| ( is_category() && ! in_array( 'category', $page_types ) )
				|| ( is_tag() && ! in_array( 'tag', $page_types ) )
				|| ( is_author() && ! in_array( 'author', $page_types ) )
				|| ( is_date() && ! in_array( 'date', $page_types ) )
				|| ( is_post_type_archive() && ! in_array( 'post-type', $page_types ) )
				|| ( is_tax() && ! in_array( 'taxonomy', $page_types ) )
			) {
				continue;
			}

			$archive_insertion_posts_count = intval( $popup['options']['archive_insertion_posts_count'] );
			// insert after archive_insertion_posts_count articles
			// or every archive_insertion_posts_count posts if prompt set to repeated
			// or at the end if the total posts count is less than the trigger count.
			if ( $post_count === $archive_insertion_posts_count
				|| ( $popup['options']['archive_insertion_is_repeating'] && 0 === $post_count % $archive_insertion_posts_count )
				|| ( $archive_insertion_posts_count >= $total_posts && $post_count === $total_posts )
			) {
					$open_tag = ! empty( $attrs ) ? $tag . ' ' . $attrs : $tag;
				$output  .= '<' . $open_tag . '>' . Newspack_Popups_Model::generate_popup( $popup ) . '</' . $tag . '>';
			}
		}
		return $output;
	}

	/**
	 * Insert inline prompts into a rendered core/post-template block on archive/home pages.
	 *
	 * Uses the render_block filter so this works with block themes. Only targets
	 * the primary Query Loop (the one that inherits the global/main query) so
	 * that secondary loops like "featured posts" or "you may also like" don't
	 * receive prompt injection.
	 *
	 * @param string   $block_content Rendered block HTML.
	 * @param array    $block         Block data array, including 'blockName'.
	 * @param WP_Block $instance      The block instance (available since WP 5.9).
	 * @return string Filtered block HTML.
	 */
	public static function insert_inline_prompt_in_block_theme_archives( $block_content, $block, $instance = null ) {
		if ( 'core/post-template' !== $block['blockName'] ) {
			return $block_content;
		}

		if ( ! is_archive() && ! is_home() ) {
			return $block_content;
		}

		// Only inject into the Query Loop that inherits the main/global query.
		// Secondary loops (custom queryId, inherit=false) should not get prompts.
		if ( $instance instanceof WP_Block ) {
			$query_context = $instance->context['query'] ?? [];
			$inherits_main = ! empty( $query_context['inherit'] );
			if ( ! $inherits_main ) {
				return $block_content;
			}
		}

		$archives_popups = array_filter( self::popups_for_post(), [ 'Newspack_Popups_Model', 'should_be_inserted_in_archive_pages' ] );

		// Split on each post item boundary. core/post-template wraps each post in
		// <li class="wp-block-post ...">. Use [\s"'] to avoid false matches on child element
		// classes like wp-block-post-title, wp-block-post-excerpt, etc.
		$parts = preg_split( '/(?=<li[^>]*\bwp-block-post[\s"\'])/', $block_content );

		if ( ! $parts || count( $parts ) < 2 ) {
			return $block_content;
		}

		// $parts[0] is the opening <ul>; $parts[1..n] are the post items.
		$post_count = count( $parts ) - 1;

		// The closing </ul> (and any content that follows it) lives in the last part because
		// preg_split's lookahead puts everything after the final post item there. Strip it off
		// so that any injected prompt <li> elements are inserted before </ul>, not after it.
		$trailing = '';
		$close_ul = strripos( $parts[ $post_count ], '</ul' );
		if ( false !== $close_ul ) {
			$trailing            = substr( $parts[ $post_count ], $close_ul );
			$parts[ $post_count ] = substr( $parts[ $post_count ], 0, $close_ul );
		}

		$output = $parts[0];

		for ( $i = 1; $i <= $post_count; $i++ ) {
			$output .= $parts[ $i ];
			$output .= self::get_inline_prompt_html_for_archive_pages( $i, 'li', $archives_popups );
		}

		$output .= $trailing;

		return $output;
	}

	/**
	 * Is the current page an AMP page?
	 *
	 * @return boolean True if AMP, otherwise false.
	 */
	public static function is_amp() {
		return function_exists( 'is_amp_endpoint' ) && is_amp_endpoint();
	}

	/**
	 * Is AMP Plus enabled on this site?
	 *
	 * @return boolean True if AMP, otherwise false.
	 */
	public static function is_amp_plus() {
		return class_exists( '\Newspack\AMP_Enhancements' ) && \Newspack\AMP_Enhancements::is_amp_plus_configured();
	}

	/**
	 * Should UI for admin users be shown?
	 *
	 * @return boolean
	 */
	public static function should_show_admin_ui() {
		$is_amp      = self::is_amp();
		$is_amp_plus = $is_amp && self::is_amp_plus();

		return Newspack_Popups_Segmentation::is_admin_user() && ( ! $is_amp || $is_amp_plus ) && ! is_admin();
	}

	/**
	 * Filter specific blocks to be ignored when validating content.
	 *
	 * @param string $content The content.
	 *
	 * @return string Filtered content.
	 */
	private static function get_validation_content( $content ) {
		$blocks   = parse_blocks( $content );
		$filtered = array_filter(
			$blocks,
			function ( $block ) {
				$excluded_blocks = [
					// Corrections are always added to the start or end of the content, so we can ignore them.
					'newspack/correction-box',
					'newspack/correction-item',
				];
				return ! in_array( $block['blockName'], $excluded_blocks, true );
			}
		);

		$filtered_html = '';
		foreach ( $filtered as $block ) {
			$filtered_html .= serialize_block( $block );
		}
		return trim( $filtered_html );
	}

	/**
	 * If true, debugging info will be logged to the newspack_popups_debug JS object.
	 *
	 * @return boolean
	 */
	private static function should_log_debug_info() {
		/**
		 * Enables debug logging for Newspack Popups (Campaigns).
		 * When enabled, debugging info is logged to the newspack_popups_debug
		 * JavaScript object, helpful for troubleshooting popup display issues.
		 *
		 * @constant NEWSPACK_POPUPS_DEBUG
		 * @type     bool
		 * @default  Debug disabled
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_POPUPS_DEBUG', true );
		 */
		return ( defined( 'WP_DEBUG' ) && WP_DEBUG ) || ( defined( 'NEWSPACK_LOG_LEVEL' ) && 1 < NEWSPACK_LOG_LEVEL ) || ( defined( 'NEWSPACK_POPUPS_DEBUG' ) && NEWSPACK_POPUPS_DEBUG ); // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Documented in plugins/newspack-plugin/includes/class-logger.php.
	}

	/**
	 * The preview slice of the view script's localized data.
	 *
	 * Separate from preview_param_names() so the localized *key* is assertable, not
	 * just the list: the front end reads `newspack_popups_view.preview_param_names`,
	 * and renaming either side alone would leave both suites green while previews
	 * silently stopped surviving a click. Named for the shape it has — a flat list of
	 * param names, where newspack_popups_data.preview_query_keys is a
	 * meta-key => param map.
	 *
	 * @return array Empty when this is not a prompt preview.
	 */
	public static function get_view_script_preview_data() {
		$names = self::preview_param_names();
		return empty( $names ) ? [] : [ 'preview_param_names' => $names ];
	}

	/**
	 * The A/B slice of the view script's localized data.
	 *
	 * Separate from enqueue_scripts(), which returns early in the test suite, so the
	 * localized keys are assertable: the front end reads `ab_tests`, `cid_cookie`,
	 * `ab_buckets` and `ab_view_as` from `newspack_popups_view`. The JS tests build
	 * that object by hand, so only the PHP side of each key name is pinned.
	 *
	 * @return array Empty when no test is live.
	 */
	public static function get_view_script_ab_data() {
		$ab_tests = Newspack_Popups_AB_Tests::get_tests_config();
		if ( empty( $ab_tests ) ) {
			return [];
		}
		$data = [
			'ab_tests'   => $ab_tests,
			'cid_cookie' => defined( 'NEWSPACK_CLIENT_ID_COOKIE_NAME' ) ? NEWSPACK_CLIENT_ID_COOKIE_NAME : 'newspack-cid', // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Internal constant owned by newspack-plugin, not publisher-configurable.
		];
		$ab_buckets = Newspack_Popups_AB_Tests::get_logged_in_buckets( $ab_tests );
		if ( ! empty( $ab_buckets ) ) {
			$data['ab_buckets'] = $ab_buckets;
		}
		// Variant preview (view_as=ab_variant:x) is echoed server-side via the
		// admin-gated View_As spec rather than parsed from the URL in JS, so a
		// non-privileged visitor cannot self-select an arm (and pollute GA).
		$view_as_spec = Newspack_Popups_View_As::parse_view_as();
		if ( ! empty( $view_as_spec['ab_variant'] ) && in_array( $view_as_spec['ab_variant'], Newspack_Popups_AB_Tests::VALID_VARIANTS, true ) ) {
			$data['ab_view_as'] = $view_as_spec['ab_variant'];
		}
		return $data;
	}

	/**
	 * The preview query param names to hand the previewed document, so it can carry
	 * them onto same-origin links and keep the preview alive across a click.
	 *
	 * Both checks earn their place, because previewed_popup_id() only reports that
	 * the request carries a `pid` — not that anyone may preview, nor that the id is a
	 * prompt. `pid` is a common campaign parameter, so without can_preview_popup() a
	 * reader arriving on `?pid=…` would have it stamped onto every link for the rest
	 * of their session while seeing no prompts at all, and an editor who follows an
	 * ad or newsletter link carrying an unrelated `pid` would get the same.
	 * is_preview_request() is the wrong test here — it also covers preset, view-as
	 * and customizer previews, which pass their state differently.
	 *
	 * The JS half of this contract has its own guard: propagation only runs inside
	 * the preview frame. See src/view/preview-links.ts.
	 *
	 * @return array Param names, empty when this is not a prompt preview.
	 */
	public static function preview_param_names() {
		$previewed_popup_id = Newspack_Popups::previewed_popup_id();
		if ( ! $previewed_popup_id || ! Newspack_Popups::can_preview_popup( $previewed_popup_id ) ) {
			return [];
		}
		return array_merge(
			[ Newspack_Popups::NEWSPACK_POPUP_PREVIEW_QUERY_PARAM ],
			array_values( Newspack_Popups::PREVIEW_QUERY_KEYS )
		);
	}

	/**
	 * Enqueue the assets needed to display the popups.
	 */
	public static function enqueue_scripts() {
		if ( defined( 'IS_TEST_ENV' ) && IS_TEST_ENV ) {
			return;
		}

		if ( self::should_show_admin_ui() ) {
			$admin_script_handle = self::ADMIN_SCRIPT_HANDLE;
			\wp_register_script(
				$admin_script_handle,
				plugins_url( '../dist/admin.js', __FILE__ ),
				[],
				filemtime( dirname( NEWSPACK_POPUPS_PLUGIN_FILE ) . '/dist/admin.js' ),
				true
			);
			\wp_register_style(
				$admin_script_handle,
				plugins_url( '../dist/admin.css', __FILE__ ),
				null,
				filemtime( dirname( NEWSPACK_POPUPS_PLUGIN_FILE ) . '/dist/admin.css' )
			);
			\wp_localize_script(
				$admin_script_handle,
				'newspack_popups_admin',
				[
					'label_visible' => __( 'Prompts Visible', 'newspack-popups' ),
					'label_hidden'  => __( 'Prompts Hidden', 'newspack-popups' ),
				]
			);
			\wp_script_add_data( $admin_script_handle, 'amp-plus', true );
			\wp_script_add_data( $admin_script_handle, 'async', true );
			\wp_enqueue_script( $admin_script_handle );
			\wp_style_add_data( $admin_script_handle, 'rtl', 'replace' );
			\wp_enqueue_style( $admin_script_handle );
		}

		// Note: always enqueue scripts even when prompts are disabled, to allow page view logging.
		$script_handle = 'newspack-popups-view';

		if ( ! self::is_amp() ) {
			\wp_register_script(
				$script_handle,
				plugins_url( '../dist/view.js', __FILE__ ),
				[
					'wp-url',
					Newspack_Popups_Criteria::SCRIPT_HANDLE,
				],
				filemtime( dirname( NEWSPACK_POPUPS_PLUGIN_FILE ) . '/dist/view.js' ),
				true
			);

			$script_data = [
				'debug'                => self::should_log_debug_info(),
				'has_disabled_prompts' => is_singular() && ! empty( get_post_meta( get_the_ID(), 'newspack_popups_has_disabled_popups', true ) ) && ! Newspack_Popups::is_preview_request(),
				// Namespaces the view script's browser storage per site, so sites
				// sharing an origin (subdirectory multisite) cannot mix state.
				'site_id'              => \get_current_blog_id(),
			];

			if ( Newspack_Popups::$segmentation_enabled ) {
				$segments = Newspack_Popups_Segmentation::get_segments( false );

				// Gather segments for all prompts to be displayed.
				foreach ( $segments as $segment ) {
					if ( ! empty( $segment ) && ! empty( $segment['criteria'] ) && ! isset( self::$segments[ $segment['id'] ] ) ) {
						self::$segments[ $segment['id'] ] = [
							'name'     => $segment['name'],
							'criteria' => $segment['criteria'],
							'priority' => $segment['priority'],
						];
					}
				}

				$script_data['segments'] = (object) self::$segments;
			}

			$donor_landing_page = Newspack_Popups_Settings::donor_landing_page();
			if ( ! empty( $donor_landing_page ) ) {
				$script_data['donor_landing_page'] = $donor_landing_page;
			}

			// Variant suppression is entirely client-side, and this call sits inside
			// the non-AMP branch, so AMP requests get no A/B config at all.
			// That is correct only because AMP prompt display is currently disabled:
			// if it is ever restored, every arm of a test would render un-suppressed
			// unless suppression is reimplemented for that path.
			$script_data = array_merge( $script_data, self::get_view_script_ab_data() );

			$script_data = array_merge( $script_data, self::get_view_script_preview_data() );

			\wp_localize_script( $script_handle, 'newspack_popups_view', $script_data );
			\wp_enqueue_script( $script_handle );
		}

		\wp_register_style(
			$script_handle,
			plugins_url( '../dist/view.css', __FILE__ ),
			null,
			filemtime( dirname( NEWSPACK_POPUPS_PLUGIN_FILE ) . '/dist/view.css' )
		);
		\wp_style_add_data( $script_handle, 'rtl', 'replace' );
		\wp_enqueue_style( $script_handle );

		// Enqueue Jetpack contact form styles if any active popups contain contact forms.
		self::maybe_enqueue_contact_form_styles();
	}

	/**
	 * Enqueue Jetpack contact form styles if any active popups contain contact forms.
	 */
	public static function maybe_enqueue_contact_form_styles() {
		// Only proceed if Jetpack contact forms are available.
		if ( ! class_exists( '\Automattic\Jetpack\Extensions\Contact_Form\Contact_Form_Block' ) ) {
			return;
		}

		// Check if any active popups contain Jetpack contact forms.
		$active_popups = Newspack_Popups_Model::retrieve_active_popups();
		foreach ( $active_popups as $popup ) {
			if ( false !== strpos( $popup['content'], 'wp:jetpack/contact-form' ) ) {
				// Enqueue the grunion.css stylesheet.
				\wp_enqueue_style( 'grunion.css' );
				break;
			}
		}
	}

	/**
	 * The popup shortcode function.
	 * Primarily, the shortcode is inserted by the plugin, but it may also be inserted manually to
	 * display a specific popup anywhere on the site.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return HTML
	 */
	public static function popup_shortcode( $atts = array() ) {
		$default_atts = [
			'id'    => 0,
			'class' => '',
		];
		$atts = \shortcode_atts( $default_atts, $atts, 'newspack-popup' );

		$found_popup = false;
		if ( Newspack_Popups::preset_popup_id() ) {
			$found_popup = Newspack_Popups_Presets::retrieve_preset_popup( Newspack_Popups::preset_popup_id() );
		} elseif ( ! empty( $atts['id'] ) && is_numeric( $atts['id'] ) ) {
			$include_unpublished = Newspack_Popups::is_preview_request();
			$found_popup         = Newspack_Popups_Model::retrieve_popup_by_id( (int) $atts['id'], $include_unpublished );
		}
		if ( ! $found_popup ) {
			return;
		}

		if (
			self::assess_has_disabled_popups( $found_popup ) ||
			// Bail if it should not be displayed.
			! self::should_display( $found_popup ) ||
			// Only inline or manual-only popups (including manual-only overlays) can be inserted via the shortcode.
			( ! Newspack_Popups_Model::is_inline( $found_popup ) && ! Newspack_Popups_Model::is_manual_only( $found_popup ) )
		) {
			return;
		}

		// A manual-only overlay keeps its pop-up behavior: the lightbox is printed in the footer like
		// any other overlay, and the scroll trigger's position marker goes into the content, where it
		// measures progress through the article rather than marking this spot. An overlay placed with
		// the block or shortcode goes ahead of automatically inserted overlays for the single overlay slot.
		if ( Newspack_Popups_Model::is_overlay( $found_popup ) ) {
			self::queue_overlay( $found_popup, true );
			return self::emit_position_marker_inline( $found_popup );
		}

		// In an article's teaser, a prompt would use up the free paragraphs, and lose its
		// form when the gate sanitizes the teaser. A prompt in the gate itself is fine.
		if ( end( self::$gate_renders ) ) {
			return;
		}

		$class_names = '';
		if ( ! empty( $atts['class'] ) ) {
			$class_names = sprintf( ' class="%s"', \esc_attr( $atts['class'] ) );
		}

		// Wrapping the inline popup in an aside element prevents the markup from being mangled
		// if the shortcode is the first block.
		return '<aside' . $class_names . '>' . Newspack_Popups_Model::generate_popup( $found_popup ) . '</aside>';
	}

	/**
	 * Whether prompts are disabled on the current page.
	 *
	 * @param array|null $popup A prompt to assess, or null to assess the page as a whole.
	 * @return bool True if popups should be disabled for current page.
	 */
	public static function assess_has_disabled_popups( $popup = null ) {
		/**
		 * Filters whether prompts are disabled on the current page.
		 *
		 * When the page as a whole is disabled, the filter runs again for each prompt,
		 * so a callback can leave up the prompts that opted in to such pages.
		 *
		 * @param bool       $disabled Whether prompts are disabled.
		 * @param array|null $popup    The prompt being assessed, or null for the page as a whole.
		 */
		return apply_filters( 'newspack_popups_assess_has_disabled_popups', false, $popup );
	}

	/**
	 * Look for popup shortcodes in a string and return their IDs.
	 *
	 * @param string $string String to assess.
	 * @return array Found shortcoded popups IDs.
	 */
	public static function get_shortcoded_popups_ids( $string ) {
		$parsed_blocks = parse_blocks( $string );

		$single_prompt_blocks    = array_filter(
			$parsed_blocks,
			function( $block ) {
				return 'newspack-popups/single-prompt' === $block['blockName'];
			}
		);
		$single_prompt_block_ids = array_reduce(
			$single_prompt_blocks,
			function( $acc, $popup ) {
				if ( ! empty( $popup['attrs']['promptId'] ) ) {
					$acc[] = intval( $popup['attrs']['promptId'] );
				}
				return $acc;
			},
			[]
		);

		preg_match_all( '/\[newspack-popup .*\]/', $string, $popup_shortcodes_in_content );

		if ( empty( $popup_shortcodes_in_content ) ) {
			return [];
		} else {
			return array_unique(
				array_merge(
					$single_prompt_block_ids,
					array_map(
						function ( $item ) {
							preg_match( '/id=["|\'](\d*)/', $item, $matches );
							if ( empty( $matches ) ) {
								return null;
							} else {
								return $matches[1];
							}
						},
						$popup_shortcodes_in_content[0]
					)
				)
			);
		}
	}

	/**
	 * If a prompt is assigned the given taxonomy, it should only be shown on posts/pages with at least one matching term.
	 * If the prompt has no terms, it should be shown regardless of the post's terms.
	 *
	 * @param object $popup The prompt to assess.
	 * @param string $taxonomy The type of taxonomy to match.
	 *
	 * @return bool Whether the prompt should be shown based on matching terms.
	 */
	public static function assess_taxonomy_filter( $popup, $taxonomy = 'category' ) {
		// For single popup preview, ensure the prompt appears in the first post loaded in the preview window.
		// But for view_as preview, we should still apply category filtering.
		if ( Newspack_Popups::is_preview_request() && ! Newspack_Popups_View_As::viewing_as_spec() ) {
			return true;
		}

		$post_terms     = get_the_terms( get_the_ID(), $taxonomy );
		$post_terms_ids = $post_terms ? array_column( $post_terms, 'term_id' ) : [];

		// Check if a post term is excluded on the popup options.
		if ( 'category' === $taxonomy ) {
			if ( 0 < count( array_intersect( $popup['options']['excluded_categories'], $post_terms_ids ) ) ) {
				return false;
			}
		}

		if ( 'post_tag' === $taxonomy ) {
			if ( 0 < count( array_intersect( $popup['options']['excluded_tags'], $post_terms_ids ) ) ) {
				return false;
			}
		}

		$popup_terms = get_the_terms( $popup['id'], $taxonomy );
		if ( false === $popup_terms ) {
			return true; // No terms on the popup, no need to compare.
		}
		return array_intersect(
			array_column( $post_terms ? $post_terms : [], 'term_id' ),
			array_column( $popup_terms, 'term_id' )
		);
	}

	/**
	 * Should Popup be rendered, based on universal conditions.
	 *
	 * @param object $popup The popup to assess.
	 * @param bool   $check_if_is_post Should the post type of post be taken into account.
	 * @return bool Should popup be shown.
	 */
	public static function should_display( $popup, $check_if_is_post = false ) {
		$post_type = get_post_type();

		// Prompts should be hidden on account related pages (e.g. password reset page).
		if ( Newspack_Popups::is_account_related_post( get_post() ) ) {
			return false;
		}

		// Context in which the popup appears.
		// 1. the taxonomy of the post.
		$is_taxonomy_matching = self::assess_taxonomy_filter( $popup, 'category' ) && self::assess_taxonomy_filter( $popup, 'post_tag' );
		// 2. the type of the post supported by this popup, if different than the global setting.
		$popup_post_types = $popup['options']['post_types'];

		$default_post_types = Newspack_Popups_Model::get_default_popup_post_types();

		sort( $popup_post_types );
		sort( $default_post_types );
		if ( $popup_post_types === $default_post_types ) {
			// Popup's post types are the same as default - global post types should be used.
			$supported_post_types = Newspack_Popups_Model::get_globally_supported_post_types();
		} else {
			// Popup's post types are *set* - different than defaults. These should override the global post types.
			$supported_post_types = $popup_post_types;
		}
		$is_post_context_matching = $is_taxonomy_matching && in_array( $post_type, $supported_post_types );

		/**
		 * Filters the result of the should_display check for each prompt.
		 *
		 * If $check_result is false, it means it failed the previous checks. Changing this to true will make the prompt appear.
		 * Use it with caution as this might result in unexpected behavior.
		 *
		 * @param bool   $check_result Whether the popup should be displayed.
		 * @param object $popup The popup to assess.
		 * @param bool   $check_if_is_post Should the post type of post be taken into account.
		 */
		return apply_filters( 'newspack_popups_should_display_prompt', $is_post_context_matching, $popup, $check_if_is_post );
	}

	/**
	 * Add an admin bar button for logged-in admins and editors to toggle Campaigns visibility.
	 */
	public static function add_preview_toggle() {
		if ( ! self::should_show_admin_ui() ) {
			return;
		}

		global $wp_admin_bar;
		$wp_admin_bar->add_menu(
			[
				'parent' => false,
				'id'     => 'campaigns_preview_toggle',
				'title'  => __( 'Prompts Visible', 'newspack-popups' ),
				'href'   => '#',
				'meta'   => [
					'class' => 'newspack-campaigns-preview-toggle',
				],
			]
		);
	}

	/**
	 * Mark this request as an Apple News exporter request.
	 */
	public static function apple_news_do_fetch_exporter() {
		self::$is_apple_news_exporting = true;
	}
}
$newspack_popups_inserter = new Newspack_Popups_Inserter();
