<?php
/**
 * Normalize parsed blocks before the WC email engine preprocesses them.
 *
 * @package Newspack
 */

namespace Newspack\Newsletters\Email_Renderers;

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites block attributes the WC email engine doesn't understand into ones it does.
 *
 * The engine renders from each block's saved markup and attributes. Anything WordPress
 * only works out at render time, through block supports, never reaches it. This runs on
 * the package's parsed-blocks filter, ahead of its own preprocessing, so the engine's
 * width and spacing calculations see the normalized attributes.
 */
class Block_Normalizer {

	/**
	 * Priority on `woocommerce_email_blocks_renderer_parsed_blocks`: before the package's
	 * own preprocessing, which runs at the default priority 10.
	 */
	const PRIORITY = 5;

	/**
	 * Gap between columns when the block sets none: core's default for the columns
	 * block (`2em`) at the email's 16px base font size, which is what the editor shows.
	 */
	const DEFAULT_COLUMNS_GAP = '32px';

	/**
	 * Blocks whose inner blocks the editor renders without padding, so they sit flush.
	 */
	const FLUSH_CONTAINERS = [ 'core/column', 'core/quote' ];

	/**
	 * Priority of the pass that runs after the package's preprocessing (priority 10).
	 */
	const AFTER_PREPROCESS_PRIORITY = 20;

	/**
	 * Column attribute marking padding that carries the columns gap (see add_columns_gap()).
	 */
	const GAP_ATTR = 'newspackColumnsGap';

	/**
	 * Class on the column cell whose padding carries the columns gap.
	 */
	const GAP_CLASS = 'newspack-columns-gap';

	/**
	 * Class marking a block whose table collapses into a single column on phones.
	 * The block's own renderer adds it; the rule lives in add_styles() below.
	 */
	const STACK_CLASS = 'newspack-stack-on-mobile';

	/**
	 * Class marking a stacked table whose two cells sit in the wrong visual order.
	 * Added alongside STACK_CLASS when the renderer emitted the text half first, which
	 * the package does for a media-text block whose media position resolves to `right`,
	 * in either direction. The rule lives in add_styles() below.
	 */
	const STACK_REVERSE_CLASS = 'newspack-stack-reverse';

	/**
	 * Whether core's block-hooks pass over `the_content` is running.
	 *
	 * @var bool
	 */
	private static bool $in_block_hooks_pass = false;

	/**
	 * Number of renders currently holding the hooks. `render_wc()` can nest, and the
	 * callbacks are shared, so only the outermost render adds and removes them.
	 *
	 * @var int
	 */
	private static int $depth = 0;

	/**
	 * Whether the email being rendered reads right to left, worked out once per render.
	 *
	 * @var bool|null
	 */
	private static ?bool $rtl = null;

	/**
	 * Register the render-scoped hooks. Called by Renderer_Controller::render_wc().
	 */
	public static function add_hooks(): void {
		if ( self::$depth++ > 0 ) {
			return;
		}
		self::$rtl = null;
		add_filter( 'woocommerce_email_blocks_renderer_parsed_blocks', [ __CLASS__, 'normalize' ], self::PRIORITY );
		add_filter( 'the_content', [ __CLASS__, 'start_block_hooks_pass' ], 7 );
		add_filter( 'the_content', [ __CLASS__, 'end_block_hooks_pass' ], 8 );
		add_filter( 'block_parser_class', [ __CLASS__, 'block_parser_class' ], 20 );
		add_filter( 'woocommerce_email_renderer_styles', [ __CLASS__, 'add_styles' ], 10 );
		add_filter( 'woocommerce_email_blocks_renderer_parsed_blocks', [ __CLASS__, 'apply_editor_gaps' ], self::AFTER_PREPROCESS_PRIORITY );
	}

	/**
	 * Remove the render-scoped hooks.
	 */
	public static function remove_hooks(): void {
		if ( self::$depth > 0 && --self::$depth > 0 ) {
			return;
		}
		remove_filter( 'woocommerce_email_blocks_renderer_parsed_blocks', [ __CLASS__, 'normalize' ], self::PRIORITY );
		remove_filter( 'the_content', [ __CLASS__, 'start_block_hooks_pass' ], 7 );
		remove_filter( 'the_content', [ __CLASS__, 'end_block_hooks_pass' ], 8 );
		remove_filter( 'block_parser_class', [ __CLASS__, 'block_parser_class' ], 20 );
		remove_filter( 'woocommerce_email_renderer_styles', [ __CLASS__, 'add_styles' ], 10 );
		remove_filter( 'woocommerce_email_blocks_renderer_parsed_blocks', [ __CLASS__, 'apply_editor_gaps' ], self::AFTER_PREPROCESS_PRIORITY );
		self::$in_block_hooks_pass = false;
		self::$rtl                 = null;
	}

	/**
	 * Mark the start of core's block-hooks pass (`apply_block_hooks_to_content_from_post_object`,
	 * `the_content` priority 8).
	 *
	 * That pass parses the content and serializes it back. During an email render the
	 * engine's parser would preprocess it on the way, and the widths the engine computes
	 * (stored in block attributes, e.g. on columns) would be serialized into the content
	 * the email is then rendered from. Computed for the wrong context (the content wrapped
	 * in a post-content block), they override the correct ones. Core's plain parser is
	 * used for that pass instead.
	 *
	 * @param mixed $content Content.
	 * @return mixed Unchanged content.
	 */
	public static function start_block_hooks_pass( mixed $content ): mixed {
		self::$in_block_hooks_pass = true;
		return $content;
	}

	/**
	 * Mark the end of core's block-hooks pass. Registered at priority 8 after core's
	 * callback, so it runs once that pass is done and before `do_blocks()` (priority 9).
	 *
	 * @param mixed $content Content.
	 * @return mixed Unchanged content.
	 */
	public static function end_block_hooks_pass( mixed $content ): mixed {
		self::$in_block_hooks_pass = false;
		return $content;
	}

	/**
	 * Use core's block parser during the block-hooks pass.
	 *
	 * @param mixed $parser_class Block parser class.
	 * @return mixed
	 */
	public static function block_parser_class( mixed $parser_class ): mixed {
		return self::$in_block_hooks_pass ? \WP_Block_Parser::class : $parser_class;
	}

	/**
	 * Normalize a list of parsed blocks.
	 *
	 * @param mixed $blocks Parsed blocks.
	 * @return mixed Normalized blocks.
	 */
	public static function normalize( mixed $blocks ): mixed {
		if ( ! is_array( $blocks ) ) {
			return $blocks;
		}
		foreach ( $blocks as $key => $block ) {
			if ( is_array( $block ) ) {
				$blocks[ $key ] = self::unwrap_plain_full_width_group( $block );
			}
		}
		return self::normalize_recursive( $blocks );
	}

	/**
	 * Apply the per-block rules that hold at any depth.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return array
	 */
	private static function normalize_recursive( array $blocks ): array {
		foreach ( $blocks as $key => $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$block = self::map_button_width( $block );
			$block = self::add_columns_gap( $block );
			$block = self::drop_palette_name_link_color( $block );
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = self::normalize_recursive( $block['innerBlocks'] );
			}
			$blocks[ $key ] = $block;
		}
		return $blocks;
	}

	/**
	 * Drop a link color stored as a bare palette name, such as `primary-text`.
	 *
	 * The default transactional emails in newspack-plugin store one, and saved copies of
	 * them keep it. It isn't a CSS color, so the editor ignores it and the link takes the text
	 * color around it. Passed through, it would override that color with an invalid one
	 * and leave the link in the client's own blue.
	 *
	 * @param array $block Parsed block.
	 * @return array
	 */
	private static function drop_palette_name_link_color( array $block ): array {
		$color = $block['attrs']['style']['elements']['link']['color']['text'] ?? null;
		if ( is_string( $color ) && preg_match( '/^(?:primary|secondary)(?:-text|-variation)?$/', $color ) ) {
			unset( $block['attrs']['style']['elements']['link']['color']['text'] );
		}
		return $block;
	}

	/**
	 * Space blocks the way the newsletter editor does.
	 *
	 * The package puts the email's block gap above every block after the first, at any
	 * depth. The editor instead stacks blocks flush and pads each one, so the gap between
	 * two blocks is the sum of their paddings (see editor_padding()): a full block gap
	 * between most, half a gap next to a spacer. Blocks inside a column or a quote get no
	 * padding there, so they sit flush (an author byline's name and role, for example). Nested
	 * markup (posts inserted by the Posts Inserter, an ad) is left alone: it sets its own
	 * spacing.
	 *
	 * @param mixed $blocks Parsed blocks, after the package's preprocessing.
	 * @return mixed
	 */
	public static function apply_editor_gaps( mixed $blocks ): mixed {
		if ( ! is_array( $blocks ) || Nested_Blocks::is_parsing() ) {
			return $blocks;
		}
		return self::apply_gaps_in( $blocks, false );
	}

	/**
	 * Recursive step of apply_editor_gaps().
	 *
	 * @param array $blocks    Parsed blocks.
	 * @param bool  $in_column Whether these blocks sit inside a column or a quote, where
	 *                         the editor gives blocks no padding.
	 * @return array
	 */
	private static function apply_gaps_in( array $blocks, bool $in_column ): array {
		$previous = null;
		foreach ( $blocks as $key => $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( $in_column ) {
				unset( $blocks[ $key ]['email_attrs']['margin-top'] );
			} elseif ( null !== $previous && isset( $block['email_attrs']['margin-top'] ) ) {
				$gap = self::editor_padding( $previous ) + self::editor_padding( $block );
				$blocks[ $key ]['email_attrs']['margin-top'] = $gap . 'px';
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$blocks[ $key ]['innerBlocks'] = self::apply_gaps_in(
					$block['innerBlocks'],
					$in_column || in_array( $block['blockName'] ?? '', self::FLUSH_CONTAINERS, true )
				);
			}
			$previous = $block;
		}
		return $blocks;
	}

	/**
	 * The vertical padding the editor canvas gives a block, top and bottom. Neighbours
	 * stack flush there, so the gap between two blocks is the sum of their paddings: half
	 * the email's block gap each, except for blocks that take none. A spacer's padding
	 * counts toward its own height, the Posts Inserter pads its posts itself, and
	 * full-width blocks are unpadded.
	 *
	 * @param array $block Parsed block.
	 * @return float Padding in px.
	 */
	private static function editor_padding( array $block ): float {
		if ( in_array( $block['blockName'] ?? '', [ 'core/spacer', 'newspack-newsletters/posts-inserter' ], true ) || 'full' === ( $block['attrs']['align'] ?? null ) ) {
			return 0.0;
		}
		return (float) Theme_Json_Builder::BLOCK_GAP / 2;
	}

	/**
	 * Give a columns block the horizontal gap the editor shows, without widening it.
	 *
	 * The editor (and the front end) falls back to core's default gap between columns,
	 * and a single blockGap value applies to both axes there. The engine only adds a gap
	 * when `blockGap.left` is set, and then as padding on top of the column widths it has
	 * already computed, so the row ends up wider than the email by the gaps.
	 *
	 * The gap is turned into start-side padding on each column after the first instead.
	 * The engine counts a column's own padding in its width, so the columns share the
	 * row the way they do in the editor. That only holds while the padding is the gap
	 * alone, nothing paints it, and the engine can measure it (px or a spacing preset).
	 * Otherwise a gap the author set is left to the engine's own handling, and the default
	 * gap is skipped rather than widening the row.
	 *
	 * @param array $block Parsed block.
	 * @return array
	 */
	private static function add_columns_gap( array $block ): array {
		if ( 'core/columns' !== ( $block['blockName'] ?? '' ) || empty( $block['innerBlocks'] ) || ! is_array( $block['innerBlocks'] ) ) {
			return $block;
		}
		$block_gap = $block['attrs']['style']['spacing']['blockGap'] ?? null;
		$author    = true;
		if ( is_array( $block_gap ) && isset( $block_gap['left'] ) && is_string( $block_gap['left'] ) && '' !== $block_gap['left'] ) {
			$gap = $block_gap['left'];
		} elseif ( is_string( $block_gap ) && '' !== $block_gap ) {
			$gap = $block_gap;
		} else {
			$gap    = self::DEFAULT_COLUMNS_GAP;
			$author = false;
		}
		if ( preg_match( '/[<>"\';{}]/', $gap ) ) {
			return $block;
		}

		$side     = self::is_rtl_email() ? 'right' : 'left';
		$keys     = array_slice( array_keys( $block['innerBlocks'] ), 1 );
		$paddable = (bool) preg_match( '/^(?:\d+(?:\.\d+)?px|0|var:preset\|spacing\|[a-z0-9_-]+)$/i', $gap );
		foreach ( $keys as $key ) {
			if ( $paddable && ! self::can_take_gap_padding( $block['innerBlocks'][ $key ], $side ) ) {
				$paddable = false;
				break;
			}
		}

		$block_gap = is_array( $block_gap ) ? $block_gap : ( is_string( $block_gap ) && '' !== $block_gap ? [ 'top' => $block_gap ] : [] );
		if ( ! $paddable ) {
			if ( $author ) {
				$block_gap['left'] = $gap;
				$block['attrs']['style']['spacing']['blockGap'] = $block_gap;
			}
			return $block;
		}
		unset( $block_gap['left'] );
		if ( empty( $block_gap ) ) {
			unset( $block['attrs']['style']['spacing']['blockGap'] );
		} else {
			$block['attrs']['style']['spacing']['blockGap'] = $block_gap;
		}
		foreach ( $keys as $key ) {
			$block['innerBlocks'][ $key ]['attrs']['style']['spacing']['padding'][ $side ] = $gap;
			$block['innerBlocks'][ $key ]['attrs'][ self::GAP_ATTR ]                      = true;
		}
		return $block;
	}

	/**
	 * Whether a column's start padding can carry the gap: it has none of its own, and
	 * no background or border that would paint the gap.
	 *
	 * @param mixed  $column Parsed column block.
	 * @param string $side   `left` or `right`.
	 * @return bool
	 */
	private static function can_take_gap_padding( mixed $column, string $side ): bool {
		if ( ! is_array( $column ) || 'core/column' !== ( $column['blockName'] ?? '' ) ) {
			return false;
		}
		$attrs = $column['attrs'] ?? [];
		$style = $attrs['style'] ?? [];
		return ! isset( $style['spacing']['padding'][ $side ] )
			&& empty( $attrs['backgroundColor'] )
			&& empty( $attrs['gradient'] )
			&& empty( $attrs['borderColor'] )
			&& empty( $style['color']['background'] )
			&& empty( $style['color']['gradient'] )
			&& empty( $style['background'] )
			&& empty( $style['border'] );
	}

	/**
	 * Whether the email reads right to left. Read from the same language
	 * Renderer_Controller::render_wc() passes the engine, so the gap lands on the side
	 * the engine pads its own column gaps.
	 *
	 * @return bool
	 */
	private static function is_rtl_email(): bool {
		if ( null === self::$rtl ) {
			self::$rtl = ( new Rendering_Context( new \WP_Theme_JSON(), [], (string) get_bloginfo( 'language' ) ) )->is_rtl();
		}
		return self::$rtl;
	}

	/**
	 * Head styles for the email, applied below the email width.
	 *
	 * Three rules. Columns stack on phones, where the editor puts no gap beside them,
	 * so the gap padding comes off. A table marked with STACK_CLASS collapses into one
	 * column, which is how a media-text block stacks its media above its text. The
	 * child combinators keep the collapse on the marked table's own rows, leaving
	 * tables nested inside its cells laid out as tables.
	 *
	 * A table marked STACK_REVERSE_CLASS as well had its two halves emitted in the
	 * opposite order, so the stacked row lays them out bottom to top and the media
	 * ends up on top, which is where WordPress puts it however the halves are
	 * arranged side by side. Reversing the row needs a flex container, since the
	 * cells are already blocks by then and block layout has no way to reorder them.
	 * A client that reads the media query but drops `display: flex` still stacks
	 * the block, in document order, so the text sits above the media there.
	 *
	 * The stacked cells drop their side padding. The package sets it asymmetrically
	 * (10px on the media cell, 0 8% on the text cell), so left in place the two
	 * halves start at different offsets and read as misaligned once they sit above
	 * each other. The package's own column stacking zeroes the same way. `box-sizing`
	 * stays as a guard: any padding that survives is then taken out of the declared
	 * width instead of added to it, which is what pushed the email wider than the
	 * screen before the padding was dropped.
	 *
	 * Rules whose selectors match nothing are dropped from the rendered email, so an
	 * email using neither feature carries neither rule.
	 *
	 * @param mixed $styles Template styles.
	 * @return string
	 */
	public static function add_styles( mixed $styles ): string {
		$side    = self::is_rtl_email() ? 'right' : 'left';
		$stack   = '.' . self::STACK_CLASS;
		$reverse = $stack . '.' . self::STACK_REVERSE_CLASS;
		return (string) $styles
			. '@media screen and (max-width: 660px) {'
			. ' .' . self::GAP_CLASS . ' { padding-' . $side . ': 0 !important; }'
			. ' ' . $stack . ', ' . $stack . ' > tbody, ' . $stack . ' > tbody > tr'
			. ' { display: block !important; width: 100% !important; }'
			. ' ' . $stack . ' > tbody > tr > td'
			. ' { box-sizing: border-box !important; display: block !important; width: 100% !important;'
			. ' padding-left: 0 !important; padding-right: 0 !important; }'
			. ' ' . $reverse . ' > tbody > tr'
			. ' { display: flex !important; flex-direction: column-reverse !important; }'
			. ' }';
	}

	/**
	 * Map a button's `style.dimensions.width` onto the `width` attribute.
	 *
	 * Since WordPress 7.1 a button's width is saved as `style.dimensions.width` (e.g. `50%`)
	 * and turned into the `wp-block-button__width-*` classes only at render time. The
	 * engine sizes buttons from the numeric `width` attribute the older format used, so
	 * without this a 7.1 button always renders at its natural width.
	 *
	 * @param array $block Parsed block.
	 * @return array
	 */
	private static function map_button_width( array $block ): array {
		if ( 'core/button' !== ( $block['blockName'] ?? '' ) || ! empty( $block['attrs']['width'] ) ) {
			return $block;
		}
		$width = $block['attrs']['style']['dimensions']['width'] ?? null;
		if ( ! is_string( $width ) || ! preg_match( '/^\s*(\d+(?:\.\d+)?)\s*%\s*$/', $width, $matches ) ) {
			return $block;
		}
		$percent = (float) $matches[1];
		if ( $percent <= 0 || $percent > 100 ) {
			return $block;
		}
		$block['attrs']['width'] = $percent;
		return $block;
	}

	/**
	 * Keep the content of a top-level full-width group in the content column.
	 *
	 * In the editor a full-width group's box spans the canvas, but its content stays in
	 * the content column, whether or not the group sets `0px` side padding. The engine
	 * treats an explicit zero as "has its own padding": it neither insets the group nor
	 * hands the email gutter down to its children, so they are sized to the full email
	 * width and run to its edge (and on phones, to the edge of the screen).
	 *
	 * Dropping the zero side padding lets the engine hand the gutter to the children, as
	 * it does for a full-width group with no padding set. A group that draws nothing of
	 * its own (no background or border) also loses its full alignment, so it renders as a
	 * plain block; groups with a background keep it and bleed via Full_Bleed_Sections.
	 * Groups with real (non-zero) side padding are left alone.
	 *
	 * @param array $block Parsed top-level block.
	 * @return array
	 */
	private static function unwrap_plain_full_width_group( array $block ): array {
		if ( 'core/group' !== ( $block['blockName'] ?? '' ) || 'full' !== ( $block['attrs']['align'] ?? '' ) ) {
			return $block;
		}
		$attrs = $block['attrs'];
		$style = $attrs['style'] ?? [];
		foreach ( [ 'left', 'right' ] as $side ) {
			$value = $style['spacing']['padding'][ $side ] ?? null;
			if ( null !== $value && ! self::is_zero( $value ) ) {
				return $block;
			}
		}
		unset( $block['attrs']['style']['spacing']['padding']['left'], $block['attrs']['style']['spacing']['padding']['right'] );

		$draws_box = ! empty( $attrs['backgroundColor'] ) || ! empty( $attrs['gradient'] ) || ! empty( $attrs['borderColor'] )
			|| ! empty( $style['color']['background'] ) || ! empty( $style['color']['gradient'] )
			|| ! empty( $style['background'] ) || ! empty( $style['border'] );
		if ( ! $draws_box ) {
			unset( $block['attrs']['align'] );
		}
		return $block;
	}

	/**
	 * Whether a CSS length is zero (`0`, `0px`, `0em`…).
	 *
	 * @param mixed $value CSS length.
	 * @return bool
	 */
	private static function is_zero( mixed $value ): bool {
		return is_string( $value ) || is_numeric( $value )
			? (bool) preg_match( '/^\s*0+(?:\.0+)?[a-z%]*\s*$/i', (string) $value )
			: false;
	}
}
