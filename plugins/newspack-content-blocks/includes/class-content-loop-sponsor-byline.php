<?php
/**
 * Content Loop v2 Sponsor Byline block.
 *
 * @package Newspack_Content_Blocks
 */

namespace Newspack_Content_Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a post's native sponsors with v1's sponsor byline markup. Newspack's
 * Byline block shows sponsors itself, so the block stays only for saved items
 * and items without a Byline. Safe without newspack-sponsors: every post then
 * has no sponsors.
 */
final class Content_Loop_Sponsor_Byline {
	/**
	 * Logo size v1 uses next to a byline.
	 */
	const LOGO_OPTIONS = [
		'maxwidth'  => 80,
		'maxheight' => 40,
	];

	/**
	 * Sponsors looked up this request, by post ID.
	 *
	 * @var array<int, array[]>
	 */
	private static $sponsors = [];

	/**
	 * The post's native sponsors, honoring the post's own sponsorship scope.
	 * Looked up once per post per request: the block and the editor's posts
	 * both need them.
	 *
	 * @param int $post_id Post ID.
	 * @return array[]
	 */
	public static function get_sponsors( int $post_id ): array {
		if ( ! $post_id || ! function_exists( '\Newspack_Sponsors\get_sponsors_for_post' ) ) {
			return [];
		}
		if ( ! isset( self::$sponsors[ $post_id ] ) ) {
			self::$sponsors[ $post_id ] = self::look_up_sponsors( $post_id );
		}
		return self::$sponsors[ $post_id ];
	}

	/**
	 * Look the post's native sponsors up.
	 *
	 * @param int $post_id Post ID.
	 * @return array[]
	 */
	private static function look_up_sponsors( int $post_id ): array {
		if ( ! Blocks::post_may_have_sponsors( $post_id ) ) {
			return [];
		}
		$scope_override = get_post_meta( $post_id, 'newspack_sponsor_sponsorship_scope', true );
		if ( 'underwritten' === $scope_override ) {
			return [];
		}
		$sponsors = \Newspack_Sponsors\get_sponsors_for_post( $post_id, 'native' === $scope_override ? null : 'native', self::LOGO_OPTIONS );
		return is_array( $sponsors ) ? array_values( $sponsors ) : [];
	}

	/**
	 * Whether the authors show alongside the sponsors. The post's own setting
	 * wins; otherwise any sponsor set to show authors shows them.
	 *
	 * The newspack-sponsors version reads the global post, so it can't serve
	 * the editor's data for posts it isn't rendering.
	 *
	 * @param array[] $sponsors Sponsors.
	 * @param int     $post_id  Post ID.
	 * @return bool
	 */
	public static function shows_authors( array $sponsors, int $post_id ): bool {
		$override = get_post_meta( $post_id, 'newspack_sponsor_native_byline_display', true );
		if ( 'author' === $override || 'sponsor' === $override ) {
			return 'author' === $override;
		}
		foreach ( $sponsors as $sponsor ) {
			if ( 'author' === ( $sponsor['sponsor_byline_display'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Render the block: the sponsor byline of the item's post, or nothing.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Saved content, unused.
	 * @param \WP_Block $block      Block instance.
	 * @return string
	 */
	public static function render( array $attributes, string $content, \WP_Block $block ): string { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		$post_id  = (int) ( $block->context['postId'] ?? 0 );
		$sponsors = self::get_sponsors( $post_id );
		if ( empty( $sponsors ) ) {
			return '';
		}

		$logos = '';
		foreach ( (array) Blocks::get_sponsor_logos( $sponsors ) as $logo ) {
			$image  = sprintf(
				'<img src="%1$s" alt="%2$s" width="%3$s" height="%4$s">',
				esc_url( $logo['src'] ),
				esc_attr( $logo['alt'] ),
				esc_attr( $logo['width'] ),
				esc_attr( $logo['height'] )
			);
			$logos .= '' === (string) $logo['url'] ? $image : sprintf( '<a href="%1$s" target="_blank" rel="sponsored nofollow">%2$s</a>', esc_url( $logo['url'] ), $image );
		}

		$bylines = (array) Blocks::get_sponsor_byline( $sponsors );
		$names   = '';
		foreach ( $bylines as $byline ) {
			$name   = esc_html( $byline['name'] );
			$names .= '<span class="author">'
				. ( '' === (string) $byline['url'] ? $name : sprintf( '<a target="_blank" rel="sponsored nofollow" href="%1$s">%2$s</a>', esc_url( $byline['url'] ), $name ) )
				. '</span>' . esc_html( $byline['sep'] );
		}

		return sprintf(
			'<div %1$s>%2$s<span class="byline sponsor-byline">%3$s %4$s</span></div>',
			get_block_wrapper_attributes( [ 'class' => self::shows_authors( $sponsors, $post_id ) ? 'entry-sponsors plus-author' : 'entry-sponsors' ] ),
			'' === $logos ? '' : '<span class="sponsor-logos">' . $logos . '</span>',
			esc_html( $bylines[0]['byline'] ?? '' ),
			$names
		);
	}

	/**
	 * The sponsor byline as data for the editor's previews, or null for a post
	 * without native sponsors.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	public static function get_editor_data( int $post_id ): ?array {
		$sponsors = self::get_sponsors( $post_id );
		if ( empty( $sponsors ) ) {
			return null;
		}
		return [
			'show_authors' => self::shows_authors( $sponsors, $post_id ),
			'sponsors'     => array_map(
				function ( $sponsor ) {
					$logo = $sponsor['sponsor_logo'] ?? [];
					return [
						'name'   => (string) $sponsor['sponsor_name'],
						'url'    => sanitize_url( (string) ( $sponsor['sponsor_url'] ?? '' ) ),
						'byline' => (string) ( $sponsor['sponsor_byline'] ?? '' ),
						'logo'   => empty( $logo['src'] ) ? null : [
							'src'    => $logo['src'],
							'width'  => $logo['img_width'],
							'height' => $logo['img_height'],
						],
					];
				},
				$sponsors
			),
		];
	}

	/**
	 * Whether an item's blocks hold both a Sponsor Byline and a Byline that
	 * shows the sponsors itself, so the Sponsor Byline would repeat them. The
	 * Byline shows sponsors only when a sponsorship plugin hooks
	 * `newspack_byline_sponsors`.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return bool
	 */
	public static function is_superseded_in( array $blocks ): bool {
		return has_filter( 'newspack_byline_sponsors' )
			&& self::holds( $blocks, Content_Loop_Labels::SPONSOR_BYLINE_BLOCK )
			&& self::holds( $blocks, 'newspack/byline' );
	}

	/**
	 * Whether a parsed block tree holds a block.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @param string  $name   Block name.
	 * @return bool
	 */
	private static function holds( array $blocks, string $name ): bool {
		foreach ( $blocks as $block ) {
			if ( $name === ( $block['blockName'] ?? '' ) || self::holds( $block['innerBlocks'] ?? [], $name ) ) {
				return true;
			}
		}
		return false;
	}
}
