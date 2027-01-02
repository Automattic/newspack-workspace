<?php
/**
 * Save button for Jetpack's sharing buttons.
 *
 * Loaded from the 'sharing_services' filter, because Sharing_Source only exists
 * once Jetpack's Sharing module has loaded.
 *
 * @package Newspack
 */

use Newspack\Newspack_UI_Icons;
use Newspack\Saved_Stories_Sharing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Sharing_Source' ) ) {
	return;
}

/**
 * Jetpack sharing source that saves the story to My Account.
 */
class Newspack_Jetpack_Save_Story extends Sharing_Source {
	/**
	 * Service short name.
	 *
	 * @var string
	 */
	public $shortname = Saved_Stories_Sharing::SERVICE;

	/**
	 * Constructor.
	 *
	 * @param string $id       Sharing source ID.
	 * @param array  $settings Sharing settings.
	 */
	public function __construct( $id, array $settings ) {
		parent::__construct( $id, $settings );

		// The parent sets this from a filter that defaults to true, and the button never leaves the page.
		$this->open_link_in_new = false;
	}

	/**
	 * Service name, shown in Jetpack's sharing settings.
	 *
	 * @return string
	 */
	public function get_name() {
		return Saved_Stories_Sharing::get_settings_name();
	}

	/**
	 * Get unique sharing ID. Similar to get_id().
	 *
	 * Jetpack's older settings screen empties the preview of services it doesn't
	 * know in the "Official buttons" style, except print previews.
	 *
	 * @return string
	 */
	public function get_class() {
		return is_admin() ? $this->id . ' preview-print' : $this->id;
	}

	/**
	 * Markup of the button.
	 *
	 * @param WP_Post $post The post object.
	 * @return string
	 */
	public function get_display( $post ) {
		if ( ! Saved_Stories_Sharing::should_display( $post ) ) {
			return '';
		}
		Saved_Stories_Sharing::enqueue_button_assets( $post );

		$labels = Saved_Stories_Sharing::get_button_labels();
		$link   = $this->get_link(
			Saved_Stories_Sharing::BUTTON_HREF,
			$labels['save'],
			$labels['save_name'],
			'',
			'sharing-' . Saved_Stories_Sharing::SERVICE . '-' . $post->ID
		);

		$tags = new WP_HTML_Tag_Processor( $link );
		if ( $tags->next_tag( 'a' ) ) {
			$tags->remove_attribute( 'aria-labelledby' );
			$tags->remove_attribute( 'title' );
			foreach ( Saved_Stories_Sharing::get_button_attributes( $post->ID ) as $name => $value ) {
				$tags->set_attribute( $name, $value );
			}
		}
		while ( $tags->next_tag( 'span' ) ) {
			if ( null === $tags->get_attribute( 'hidden' ) ) {
				$tags->add_class( 'newspack-save-story__label' );
				$tags->set_attribute( 'data-save', $labels['save'] );
				$tags->set_attribute( 'data-saved', $labels['saved'] );
				break;
			}
		}
		$link = $tags->get_updated_html();
		return 'text' === $this->button_style ? $link : $this->add_icon( $link, Saved_Stories_Sharing::get_icons() );
	}

	/**
	 * Load the button's styles in the head, so it is styled when it first shows.
	 */
	public function display_header() {
		if ( Saved_Stories_Sharing::should_display( get_queried_object() ) ) {
			Saved_Stories_Sharing::enqueue_button_style();
		}
	}

	/**
	 * Saving needs the reader's session, which AMP pages don't have.
	 *
	 * @param WP_Post $post The post object.
	 * @return false
	 */
	public function get_amp_display( $post ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		return false;
	}

	/**
	 * Markup of the button in Jetpack's sharing settings preview.
	 *
	 * @param bool        $echo         Whether to print the markup.
	 * @param bool        $force_smart  Whether to force the official button.
	 * @param string|null $button_style Button style.
	 * @return string|void
	 */
	public function display_preview( $echo = true, $force_smart = false, $button_style = null ) {
		$markup = $this->add_icon( parent::display_preview( false, $force_smart, $button_style ), Newspack_UI_Icons::get_svg( 'bookmark' ) );
		if ( ! $echo ) {
			return $markup;
		}
		echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by Jetpack and add_icon().
	}

	/**
	 * Insert icon markup at the start of a sharing link. Jetpack draws its own icons
	 * with a font and escapes the link text, so ours goes in afterwards.
	 *
	 * @param string $link Sharing link markup.
	 * @param string $icon Icon markup.
	 * @return string
	 */
	private function add_icon( $link, $icon ) {
		return (string) preg_replace_callback(
			'/<a\b[^>]*>/',
			fn( $matches ) => $matches[0] . $icon,
			(string) $link,
			1
		);
	}
}
