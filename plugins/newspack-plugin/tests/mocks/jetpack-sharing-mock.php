<?php // phpcs:disable WordPress.Files.FileName.InvalidClassFileName
/**
 * Stand-in for Jetpack's Sharing_Source, which only exists once its Sharing module
 * has loaded.
 *
 * @package Newspack\Tests
 */

if ( ! class_exists( 'Sharing_Source' ) ) {
	/**
	 * Minimal Sharing_Source: the link markup Jetpack 16.5 prints.
	 */
	abstract class Sharing_Source { // phpcs:ignore Generic.Classes.OpeningBraceSameLine
		/**
		 * Button style.
		 *
		 * @var string
		 */
		public $button_style = 'icon-text';

		/**
		 * Service ID.
		 *
		 * @var string
		 */
		protected $id;

		/**
		 * Constructor.
		 *
		 * @param string $id       Service ID.
		 * @param array  $settings Settings.
		 */
		public function __construct( $id, array $settings ) {
			$this->id           = $id;
			$this->button_style = $settings['button_style'] ?? 'icon-text';
		}

		/**
		 * Sharing link markup.
		 *
		 * @param string $url             URL.
		 * @param string $text            Text.
		 * @param string $accessible_name Accessible name.
		 * @param string $query           Query.
		 * @param string $id              Shared ID.
		 * @return string
		 */
		public function get_link( $url, $text, $accessible_name = '', $query = '', $id = '' ) {
			return sprintf(
				'<a rel="nofollow" data-shared="%1$s" class="share-%2$s sd-button share-icon" href="%3$s" target="_self" aria-labelledby="%1$s"><span id="%1$s" hidden>%4$s</span><span>%5$s</span></a>',
				esc_attr( $id ),
				esc_attr( $this->id ),
				esc_url( $url . $query ),
				esc_html( $accessible_name ),
				esc_html( $text )
			);
		}
	}
}
