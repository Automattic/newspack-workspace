<?php
/**
 * Comments Panel Content Block.
 *
 * @package Newspack
 */

namespace Newspack\Blocks\Comments_Panel;

defined( 'ABSPATH' ) || exit;

/**
 * Comments_Panel_Content_Block Class.
 */
final class Comments_Panel_Content_Block {

	/**
	 * Whether the panel has already been rendered on this request.
	 * Comments are page-level, so only one panel is output per page.
	 *
	 * @var bool
	 */
	private static $rendered = false;

	/**
	 * Initializes the block.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_block' ] );
	}

	/**
	 * Registers the block type.
	 *
	 * @return void
	 */
	public static function register_block() {
		register_block_type_from_metadata(
			__DIR__ . '/block.json',
			[
				'render_callback' => [ __CLASS__, 'render_block' ],
			]
		);
	}

	/**
	 * Block render callback. Outputs the panel once per page; subsequent calls
	 * render nothing so multiple trigger buttons all control a single panel.
	 *
	 * @param array  $attributes Block attributes.
	 * @param string $content    InnerBlocks HTML.
	 *
	 * @return string Block HTML.
	 */
	public static function render_block( array $attributes, string $content ) {
		// Return before taking the page's one panel slot, so a copy in post content
		// can't claim it.
		if ( self::$rendered || doing_filter( 'the_content' ) ) {
			return '';
		}
		self::$rendered = true;

		// The view script only loads this post's own comment pages into the panel.
		// The permalink goes in an inline script, which post content can't write,
		// rather than an attribute on the panel, which it can.
		wp_add_inline_script(
			generate_block_asset_handle( 'newspack/comments-panel', 'viewScript' ),
			'window.newspackCommentsPanel = ' . wp_json_encode( [ 'permalink' => (string) get_permalink() ] ) . ';',
			'before'
		);

		$overlay_color = $attributes['overlayColor'] ?? '';

		$panel_class = 'comments-panel__panel is-layout-constrained comments-panel__panel--right';

		$extra_attributes = [
			'id'                      => 'newspack-comments-panel',
			'class'                   => $panel_class,
			'data-overlay-color'      => $overlay_color,
			'data-rate-limit-message' => __( 'You are posting comments too quickly. Please wait a moment before trying again.', 'newspack-plugin' ),
			'data-error-message'      => __( 'Your comment could not be posted. Please try again.', 'newspack-plugin' ),
			'aria-hidden'             => 'true',
			'inert'                   => 'true',
			'role'                    => 'dialog',
			'aria-modal'              => 'true',
			'aria-label'              => __( 'Comments', 'newspack-plugin' ),
		];
		$wrapper_attributes = get_block_wrapper_attributes( $extra_attributes );

		ob_start();
		?>
		<div <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<div class="comments-panel__close-wrapper">
				<button type="button" class="comments-panel__close">
					<span class="comments-panel__icon" aria-hidden="true">
						<?php \Newspack\Newspack_UI_Icons::print_svg( 'close' ); ?>
					</span>
					<span class="screen-reader-text">
						<?php esc_html_e( 'Close Comments', 'newspack-plugin' ); ?>
					</span>
				</button>
			</div>

			<div class="comments-panel__content">
				<?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}
}

Comments_Panel_Content_Block::init();
