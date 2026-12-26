<?php
/**
 * Avatar Block.
 *
 * @package Newspack
 */

namespace Newspack\Blocks\Avatar;

use Newspack;
use Newspack\Blocks;
use Newspack\Bylines;
use Newspack\Blocks\Byline\Byline_Sponsors;

defined( 'ABSPATH' ) || exit;

/**
 * Avatar_Block Class
 */
final class Avatar_Block {
	/**
	 * How far each overlapped avatar covers the previous one, as a fraction of the avatar size.
	 *
	 * Matches the negative margin in style.scss.
	 */
	const OVERLAP = 0.175;

	/**
	 * Gap in pixels between overlapped avatars.
	 */
	const OVERLAP_GAP = 2;

	/**
	 * Initializes the block.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'init', [ __CLASS__, 'register_block' ] );
		add_action( 'init', [ __CLASS__, 'register_block_styles' ] );
	}

	/**
	 * Register newspack avatar block styles.
	 *
	 * @return void
	 */
	public static function register_block_styles(): void {
		register_block_style(
			'newspack/avatar',
			[
				'name'       => 'overlapped',
				'label'      => __( 'Overlapped', 'newspack-plugin' ),
				'is_default' => true,
			]
		);
		register_block_style(
			'newspack/avatar',
			[
				'name'  => 'spaced',
				'label' => __( 'Spaced', 'newspack-plugin' ),
			]
		);
	}

	/**
	 * Register newpack avatar block.
	 *
	 * @return void
	 */
	public static function register_block(): void {
		register_block_type_from_metadata(
			__DIR__ . '/block.json',
			[
				'render_callback' => [ __CLASS__, 'render_block' ],
				'uses_context'    => [ 'postId', 'postType', 'newspack-blocks/author' ],
			]
		);
	}

	/**
	 * Block render callback.
	 *
	 * @param array     $attributes The block attributes.
	 * @param string    $content    The block content.
	 * @param \WP_Block $block      The block.
	 *
	 * @return string The block HTML.
	 */
	public static function render_block( array $attributes, string $content, \WP_Block $block ): string {
		Blocks::enqueue_frontend_style();

		$image_size     = $attributes['size'] ?? 48;
		$link_to_author = $attributes['linkToAuthorArchive'] ?? false;

		// Check for parent block context first (nested mode - single author).
		$author_from_parent = $block->context['newspack-blocks/author'] ?? null;
		if ( ! empty( $author_from_parent ) ) {
			return self::render_single_author_avatar( $author_from_parent, $attributes );
		}

		// Standalone mode: get authors from post context.
		$post_id = $block->context['postId'] ?? null;

		if ( empty( $post_id ) ) {
			return '';
		}

		$sponsors = Byline_Sponsors::get( (int) $post_id );
		if ( Byline_Sponsors::replaces_authors( $sponsors ) ) {
			return self::render_sponsor_logos( $sponsors['sponsors'], $attributes );
		}

		$authors = self::get_avatar_authors( $post_id );

		if ( empty( $authors ) ) {
			return '';
		}

		$wrapper_attributes = get_block_wrapper_attributes( [ 'style' => '--avatar-size: ' . esc_attr( $image_size ) . 'px;' ] );
		// Set on each avatar, as in the editor: get_block_wrapper_attributes() drops url(data:...) values, since the data: scheme fails wp_kses_bad_protocol().
		$overlap_mask_style = count( $authors ) > 1 ? self::get_overlap_mask_style( $attributes ) : '';

		ob_start();
		?>
		<div <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<?php
			foreach ( $authors as $index => $author ) :
				$avatar_args = [ 'size' => $image_size * 2 ];
				if ( isset( $author->type ) && 'guest-author' === $author->type ) {
					$avatar_args['user_type'] = 'guest-user';
				}
				self::render_avatar_image(
					get_avatar_url( $author->ID, $avatar_args ),
					$author->display_name,
					get_author_posts_url( $author->ID ),
					$image_size,
					$link_to_author,
					$attributes,
					$overlap_mask_style
				);
			endforeach;
			?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render the logos of sponsors that replace the post's authors, in the avatars' place.
	 *
	 * @param array[] $sponsors   Sponsors from Byline_Sponsors::get().
	 * @param array   $attributes Block attributes.
	 *
	 * @return string The logos HTML, or an empty string when no sponsor has a logo.
	 */
	private static function render_sponsor_logos( array $sponsors, array $attributes ): string {
		$sponsors = array_values( array_filter( $sponsors, fn( array $sponsor ) => ! empty( $sponsor['logo'] ) ) );
		if ( empty( $sponsors ) ) {
			return '';
		}

		$image_size         = $attributes['size'] ?? 48;
		$wrapper_attributes = get_block_wrapper_attributes(
			[
				'class' => 'has-sponsor-logos',
				'style' => '--avatar-size: ' . esc_attr( $image_size ) . 'px;',
			]
		);
		$overlap_mask_style = count( $sponsors ) > 1 ? self::get_overlap_mask_style( $attributes ) : '';

		ob_start();
		?>
		<div <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<?php
			foreach ( $sponsors as $sponsor ) :
				self::render_avatar_image(
					$sponsor['logo']['src'],
					$sponsor['name'],
					$sponsor['url'],
					$image_size,
					! empty( $attributes['linkToAuthorArchive'] ),
					$attributes,
					$overlap_mask_style,
					true
				);
			endforeach;
			?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render a single author's avatar from parent block context.
	 *
	 * @param array $author     Author data from parent context.
	 * @param array $attributes Block attributes.
	 *
	 * @return string The avatar HTML.
	 */
	public static function render_single_author_avatar( array $author, array $attributes ): string {
		$image_size     = $attributes['size'] ?? 48;
		$link_to_author = $attributes['linkToAuthorArchive'] ?? false;

		// Resolve avatar at the block's own size. The parent context's 'avatar' key
		// signals that a real (non-default) avatar exists; avatarHideDefault controls
		// whether to fall back to the gravatar default when no custom avatar is set.
		$has_parent_avatar = ! empty( $author['avatar'] );
		$hide_default      = ! empty( $author['avatarHideDefault'] );

		if ( ! empty( $author['id'] ) && ( $has_parent_avatar || ! $hide_default ) ) {
			$avatar_args = [ 'size' => $image_size * 2 ];
			if ( ! empty( $author['is_guest'] ) ) {
				$avatar_args['user_type'] = 'guest-user';
			}
			$avatar_url = get_avatar_url( $author['id'], $avatar_args );
		} else {
			$avatar_url = '';
		}

		if ( empty( $avatar_url ) ) {
			return '';
		}

		$author_name = $author['name'] ?? '';
		$author_url  = $author['url'] ?? '';

		$wrapper_attributes = get_block_wrapper_attributes( [ 'style' => '--avatar-size: ' . esc_attr( $image_size ) . 'px;' ] );

		ob_start();
		?>
		<div <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<?php
			self::render_avatar_image(
				$avatar_url,
				$author_name,
				$author_url,
				$image_size,
				$link_to_author,
				$attributes
			);
			?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render a single avatar image, optionally wrapped in a link.
	 *
	 * @param string $avatar_url      Avatar image URL.
	 * @param string $author_name     Author display name (used as alt text).
	 * @param string $author_url      Author archive URL (empty to skip the link).
	 * @param int    $image_size      Avatar size in pixels.
	 * @param bool   $link_to_author  Whether to wrap the image in a link.
	 * @param array  $attributes      Block attributes (for border props).
	 * @param string $mask_style      Overlap mask declaration for the avatar wrapper, or empty.
	 * @param bool   $is_sponsor      Whether the image is a sponsor's logo, linked to the sponsor's site.
	 *
	 * @return void Outputs directly (callers are inside ob_start).
	 */
	private static function render_avatar_image( string $avatar_url, string $author_name, string $author_url, int $image_size, bool $link_to_author, array $attributes, string $mask_style = '', bool $is_sponsor = false ): void {
		$border_attributes = function_exists( 'get_block_core_avatar_border_attributes' )
			? get_block_core_avatar_border_attributes( $attributes )
			: [
				'class' => '',
				'style' => '',
			];

		$class     = 'avatar avatar-' . esc_attr( $image_size ) . ' photo wp-block-newspack-avatar__image ' . ( $is_sponsor ? 'is-sponsor-logo ' : '' ) . ( $border_attributes['class'] ?? '' );
		$show_link = $link_to_author && ! empty( $author_url );
		?>
		<div class="newspack-avatar-wrapper"<?php echo $mask_style ? ' style="' . esc_attr( $mask_style ) . '"' : ''; ?>>
			<?php if ( $show_link ) : ?>
				<a href="<?php echo esc_url( $author_url ); ?>" class="wp-block-newspack-avatar__link"<?php echo $is_sponsor ? ' target="_blank" rel="sponsored nofollow"' : ''; ?>>
			<?php endif; ?>
			<img
				src="<?php echo esc_url( $avatar_url ); ?>"
				class="<?php echo esc_attr( $class ); ?>"
				alt="<?php echo esc_attr( $author_name ); ?>"
				width="<?php echo esc_attr( $image_size ); ?>"
				height="<?php echo esc_attr( $image_size ); ?>"
				style="<?php echo esc_attr( $border_attributes['style'] ?? '' ); ?>"
			/>
			<?php if ( $show_link ) : ?>
				</a>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Whether the avatars overlap. Overlapped is the default style, so every
	 * block overlaps unless it uses the Spaced style, including blocks saved
	 * with a style class that is no longer registered.
	 *
	 * @param array $attributes Block attributes.
	 *
	 * @return bool
	 */
	private static function is_overlapped( array $attributes ): bool {
		return ! in_array( 'is-style-spaced', explode( ' ', $attributes['className'] ?? '' ), true );
	}

	/**
	 * Generate the --overlap-mask and --overlap-mask-rtl CSS custom properties for the overlapped avatar style.
	 *
	 * Builds an SVG mask that cuts the next avatar's shape, grown by a 2px gap on
	 * every side, out of the previous avatar, where the next avatar overlaps it.
	 * The cutout's <rect rx="..."> follows the actual border-radius. The RTL
	 * variant mirrors the cutout to the left edge.
	 *
	 * @param array $attributes Block attributes.
	 *
	 * @return string CSS fragment (e.g. "--overlap-mask: url(data:...); --overlap-mask-rtl: url(data:...);") or empty string.
	 */
	private static function get_overlap_mask_style( array $attributes ): string {
		if ( ! self::is_overlapped( $attributes ) ) {
			return '';
		}

		$radius = $attributes['style']['border']['radius'] ?? '100%';

		// Per-corner object: use the value if all corners are the same.
		if ( is_array( $radius ) ) {
			$values = array_values( $radius );
			if ( count( array_unique( $values ) ) === 1 ) {
				$radius = $values[0];
			} else {
				return '';
			}
		}

		if ( ! is_string( $radius ) || ! preg_match( '/^-?\d*\.?\d/', $radius ) ) {
			return '';
		}

		$image_size  = $attributes['size'] ?? 48;
		$cutout_size = $image_size + 2 * self::OVERLAP_GAP;

		if ( str_ends_with( $radius, '%' ) ) {
			$radius_px = ( (float) $radius / 100 ) * $image_size;
		} elseif ( str_ends_with( $radius, 'rem' ) || str_ends_with( $radius, 'em' ) ) {
			// Approximate em/rem using the 16px browser default base font size.
			$radius_px = (float) $radius * 16;
		} else {
			// px or plain number.
			$radius_px = (float) $radius;
		}

		if ( ! is_finite( $radius_px ) ) {
			return '';
		}

		$cutout_rx = round( max( 0, min( $cutout_size / 2, $radius_px + self::OVERLAP_GAP ) ), 2 );
		$next_x    = $image_size * ( 1 - self::OVERLAP );

		return '--overlap-mask: ' . self::get_overlap_mask_url( $image_size, round( $next_x - self::OVERLAP_GAP, 2 ), $cutout_size, $cutout_rx ) . '; '
			. '--overlap-mask-rtl: ' . self::get_overlap_mask_url( $image_size, round( -$next_x - self::OVERLAP_GAP, 2 ), $cutout_size, $cutout_rx ) . ';';
	}

	/**
	 * Build the SVG mask data URL for one overlap direction.
	 *
	 * @param int|float $image_size  Avatar size in pixels.
	 * @param float     $cutout_x    Left edge of the cutout, in the avatar's coordinates.
	 * @param int|float $cutout_size Width and height of the cutout.
	 * @param float     $cutout_rx   Corner radius of the cutout.
	 *
	 * @return string CSS url() value.
	 */
	private static function get_overlap_mask_url( $image_size, float $cutout_x, $cutout_size, float $cutout_rx ): string {
		// An internal <mask> uses luminance (white=visible, black=hidden), then a white rect is painted
		// through it, so the result has real alpha transparency for CSS mask-image's default alpha mode.
		$cutout_y = -self::OVERLAP_GAP;
		$svg      = "<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 {$image_size} {$image_size}'>"
			. "<defs><mask id='m'><rect width='{$image_size}' height='{$image_size}' fill='white'/>"
			. "<rect x='{$cutout_x}' y='{$cutout_y}' width='{$cutout_size}' height='{$cutout_size}' rx='{$cutout_rx}' ry='{$cutout_rx}' fill='black'/>"
			. '</mask></defs>'
			. "<rect width='{$image_size}' height='{$image_size}' fill='white' mask='url(#m)'/>"
			. '</svg>';

		return 'url(data:image/svg+xml,' . rawurlencode( $svg ) . ')';
	}

	/**
	 * Get the authors whose avatars should be displayed.
	 *
	 * Resolution order:
	 * 1. Custom byline authors (if byline feature is enabled and active for this post).
	 *    If the byline is active but contains no author shortcodes, returns empty — the
	 *    avatar block should not render for text-only bylines like "By Staff Reporter".
	 * 2. CoAuthors Plus authors.
	 * 3. Default WordPress post author.
	 *
	 * @param int $post_id Post ID.
	 * @return array Author objects, or empty array if no authors to display.
	 */
	private static function get_avatar_authors( int $post_id ): array {
		// Custom byline takes full control when active.
		if ( class_exists( 'Newspack\Bylines' ) && Bylines::is_enabled() ) {
			$byline_is_active = get_post_meta( $post_id, Bylines::META_KEY_ACTIVE, true );
			if ( $byline_is_active ) {
				$byline_authors = Bylines::get_post_byline_authors( $post_id );
				// Return whatever the byline provides — even if empty. A text-only byline
				// (no [Author] shortcodes) intentionally produces no avatars.
				return ! empty( $byline_authors ) ? array_filter( $byline_authors ) : [];
			}
		}

		// CoAuthors Plus.
		if ( function_exists( 'get_coauthors' ) ) {
			$coauthors = get_coauthors( $post_id );
			if ( ! empty( $coauthors ) ) {
				return $coauthors;
			}
		}

		// Default WordPress author.
		$default_author = get_userdata( get_post_field( 'post_author', $post_id ) );
		return $default_author ? [ $default_author ] : [];
	}
}

Avatar_Block::init();
