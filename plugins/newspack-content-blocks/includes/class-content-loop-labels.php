<?php
/**
 * Content Loop v2 label blocks: sponsor, category and tag labels.
 *
 * @package Newspack_Content_Blocks
 */

namespace Newspack_Content_Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and renders the labels a Content Loop v2 item can show above a
 * post's title. Each prints v1's label markup, or nothing when the post has no
 * such label.
 */
final class Content_Loop_Labels {
	const SPONSOR_BLOCK = 'newspack-blocks/content-loop-sponsor';

	const CATEGORY_BLOCK = 'newspack-blocks/content-loop-category';

	const TAG_LABELS_BLOCK = 'newspack-blocks/content-loop-tag-labels';

	const BLOCKS = [ self::SPONSOR_BLOCK, self::CATEGORY_BLOCK, self::TAG_LABELS_BLOCK ];

	/**
	 * Add hooks.
	 */
	public static function init(): void {
		add_action( 'init', [ __CLASS__, 'register_blocks' ] );
	}

	/**
	 * Register the blocks, on every site, so saved v2 content renders whatever
	 * the theme.
	 */
	public static function register_blocks(): void {
		$callbacks = [
			'content-loop-sponsor'    => [ __CLASS__, 'render_sponsor' ],
			'content-loop-category'   => [ __CLASS__, 'render_category' ],
			'content-loop-tag-labels' => [ __CLASS__, 'render_tag_labels' ],
		];
		foreach ( $callbacks as $dir => $callback ) {
			register_block_type(
				NEWSPACK_CONTENT_BLOCKS_PLUGIN_DIR . 'src/blocks/' . $dir,
				[ 'render_callback' => $callback ]
			);
		}
	}

	/**
	 * Label blocks that can show something on this site: the sponsor label
	 * needs newspack-sponsors, tag labels need newspack-plugin.
	 *
	 * @return string[]
	 */
	public static function get_available_blocks(): array {
		$blocks = [ self::CATEGORY_BLOCK ];
		if ( function_exists( '\Newspack_Sponsors\get_all_sponsors' ) ) {
			$blocks[] = self::SPONSOR_BLOCK;
		}
		if ( class_exists( '\Newspack\Tag_Labels' ) ) {
			$blocks[] = self::TAG_LABELS_BLOCK;
		}
		return $blocks;
	}

	/**
	 * Markup without the label blocks this site can't show. Kept in a transient
	 * for each locale, as removing them means parsing all the markup, and
	 * prepared again when the markup or the label blocks change.
	 *
	 * @param string[] $contents  Block markup, by key.
	 * @param string   $transient Name of the transient, without the locale.
	 * @return string[] Block markup, by the same keys.
	 */
	public static function strip_unavailable_blocks( array $contents, string $transient ): array {
		$transient         .= '_' . determine_locale();
		$unavailable_labels = array_values( array_diff( self::BLOCKS, self::get_available_blocks() ) );
		$hash               = md5( wp_json_encode( [ NEWSPACK_CONTENT_BLOCKS_VERSION, $contents, $unavailable_labels ] ) );
		$cached             = get_transient( $transient );
		if ( is_array( $cached ) && ( $cached['hash'] ?? '' ) === $hash && is_array( $cached['contents'] ?? null ) ) {
			return $cached['contents'];
		}

		$stripped = array_map( fn( string $content ): string => self::strip_blocks( $content, $unavailable_labels ), $contents );
		set_transient(
			$transient,
			[
				'hash'     => $hash,
				'contents' => $stripped,
			],
			WEEK_IN_SECONDS
		);
		return $stripped;
	}

	/**
	 * Remove blocks from saved markup, keeping everything around them.
	 *
	 * @param string   $content Block markup.
	 * @param string[] $names   Names of the blocks to remove.
	 * @return string
	 */
	public static function strip_blocks( string $content, array $names ): string {
		if ( empty( $names ) ) {
			return $content;
		}
		return serialize_blocks( self::strip_parsed_blocks( parse_blocks( $content ), $names ) );
	}

	/**
	 * Remove blocks from a parsed block list, and their places in each parent's
	 * inner content.
	 *
	 * @param array[]  $blocks Parsed blocks.
	 * @param string[] $names  Names of the blocks to remove.
	 * @return array[]
	 */
	private static function strip_parsed_blocks( array $blocks, array $names ) {
		$kept = [];
		foreach ( $blocks as $block ) {
			if ( in_array( $block['blockName'], $names, true ) ) {
				continue;
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$inner_content = [];
				$index         = 0;
				foreach ( $block['innerContent'] as $chunk ) {
					if ( null !== $chunk ) {
						$inner_content[] = $chunk;
						continue;
					}
					if ( ! in_array( $block['innerBlocks'][ $index ]['blockName'], $names, true ) ) {
						$inner_content[] = null;
					}
					++$index;
				}
				$block['innerContent'] = $inner_content;
				$block['innerBlocks']  = self::strip_parsed_blocks( $block['innerBlocks'], $names );
			}
			$kept[] = $block;
		}
		return $kept;
	}

	/**
	 * ID of the post a label block shows, or 0 outside a v2 item.
	 *
	 * @param \WP_Block $block Block instance.
	 * @return int
	 */
	private static function get_post_id( $block ) {
		if ( ! $block instanceof \WP_Block ) {
			return 0;
		}
		return (int) ( $block->context['postId'] ?? 0 );
	}

	/**
	 * Render the sponsor label: the first sponsor's flag, as v1 shows it.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Saved content, unused.
	 * @param \WP_Block $block      Block instance.
	 * @return string
	 */
	public static function render_sponsor( array $attributes, string $content, \WP_Block $block ): string { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		$post_id = self::get_post_id( $block );
		if ( ! $post_id ) {
			return '';
		}
		$label = Blocks::get_sponsor_label( Blocks::get_all_sponsors( $post_id ) );
		if ( empty( $label ) ) {
			return '';
		}
		return sprintf(
			'<div %1$s><span class="flag">%2$s</span></div>',
			get_block_wrapper_attributes( [ 'class' => 'cat-links sponsor-label' ] ),
			esc_html( $label )
		);
	}

	/**
	 * Render the category label: the primary or first category, hidden on a
	 * sponsored post unless its sponsor shows categories, as v1 does.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Saved content, unused.
	 * @param \WP_Block $block      Block instance.
	 * @return string
	 */
	public static function render_category( array $attributes, string $content, \WP_Block $block ): string { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		$post_id = self::get_post_id( $block );
		if ( ! $post_id ) {
			return '';
		}
		$sponsors = Blocks::get_all_sponsors( $post_id );
		if ( ! empty( $sponsors ) && ! Blocks::newspack_display_sponsors_and_categories( $sponsors ) ) {
			return '';
		}
		$category = Blocks::get_primary_category_link( $post_id );
		if ( '' === $category ) {
			return '';
		}
		return sprintf(
			'<div %1$s>%2$s</div>',
			get_block_wrapper_attributes( [ 'class' => 'cat-links' ] ),
			wp_kses_post( $category )
		);
	}

	/**
	 * Render the post's tag labels with v1's markup.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Saved content, unused.
	 * @param \WP_Block $block      Block instance.
	 * @return string
	 */
	public static function render_tag_labels( array $attributes, string $content, \WP_Block $block ): string { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		$post_id = self::get_post_id( $block );
		if ( ! $post_id ) {
			return '';
		}
		$labels = Blocks::get_tag_labels( $post_id );
		if ( empty( $labels ) || ! is_array( $labels ) ) {
			return '';
		}
		$html = '';
		foreach ( $labels as $label ) {
			if ( empty( $label['flag'] ) ) {
				continue;
			}
			if ( ! empty( $label['link'] ) ) {
				$html .= sprintf( '<a class="newspack-tag-label tag-label flag" href="%1$s" rel="tag">%2$s</a>', esc_url( $label['link'] ), esc_html( $label['flag'] ) );
			} else {
				$html .= sprintf( '<span class="newspack-tag-label tag-label flag">%s</span>', esc_html( $label['flag'] ) );
			}
		}
		if ( '' === $html ) {
			return '';
		}
		return sprintf(
			'<div %1$s>%2$s</div>',
			get_block_wrapper_attributes( [ 'class' => 'newspack-tag-labels tag-labels' ] ),
			$html
		);
	}
}
