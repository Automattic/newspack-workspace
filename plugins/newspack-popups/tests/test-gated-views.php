<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class GatedViews Test
 *
 * @package Newspack_Popups
 */

/**
 * Prompts on gated views: hidden by default, shown when the prompt opts in with
 * the "Show on gated content" setting.
 *
 * Newspack's content gate is a separate plugin, so its two effects on a gated
 * article are reproduced here: it disables prompts, except the ones that opted
 * in, and it replaces the article body with a teaser and the gate.
 */
class GatedViewsTest extends WP_UnitTestCase_PageWithPopups {
	const GATED_CONTENT = '<p>Teaser.</p><div class="gate">Sign in to read.</div>';

	/**
	 * Gate every view.
	 */
	public function set_up() {
		parent::set_up();
		wp_delete_post( self::$popup_id );

		add_filter(
			'newspack_popups_assess_has_disabled_popups',
			function( $disabled, $popup = null ) {
				return empty( $popup['options']['show_on_gated_views'] ) ? true : $disabled;
			},
			10,
			2
		);
		add_filter(
			'the_content',
			function() {
				return self::GATED_CONTENT;
			},
			999
		);
	}

	/**
	 * Create a prompt that shows on gated views.
	 *
	 * @param string $content Prompt content.
	 * @param array  $options Prompt options.
	 * @return int Prompt ID.
	 */
	private function create_opted_in_prompt( $content, $options ) {
		return $this->createPopup( $content, array_merge( [ 'show_on_gated_views' => true ], $options ) );
	}

	/**
	 * Get the markup printed above the site header.
	 *
	 * @return string
	 */
	private static function get_above_header_markup() {
		ob_start();
		Newspack_Popups_Inserter::insert_before_header();
		return ob_get_clean();
	}

	/**
	 * Only prompts that opted in are eligible on a gated view.
	 */
	public function test_only_opted_in_prompts_show_above_the_header() {
		$this->createPopup( 'Default prompt.', [ 'placement' => 'above_header' ] );
		$this->create_opted_in_prompt( 'Opted-in prompt.', [ 'placement' => 'above_header' ] );
		$this->renderPost();

		$markup = self::get_above_header_markup();
		self::assertStringContainsString( 'Opted-in prompt.', $markup );
		self::assertStringNotContainsString( 'Default prompt.', $markup );
	}

	/**
	 * The same rule holds for prompts placed with a block or the shortcode, such as in a footer.
	 */
	public function test_only_opted_in_prompts_show_where_placed_by_hand() {
		$default_id  = $this->createPopup( 'Default prompt.', [ 'placement' => 'manual' ] );
		$opted_in_id = $this->create_opted_in_prompt( 'Opted-in prompt.', [ 'placement' => 'manual' ] );
		$this->renderPost();

		self::assertStringContainsString( 'Opted-in prompt.', do_shortcode( '[newspack-popup id="' . $opted_in_id . '"]' ) );
		self::assertSame( '', do_shortcode( '[newspack-popup id="' . $default_id . '"]' ) );
	}

	/**
	 * A scroll-triggered overlay is revealed by a marker inside the article content.
	 * The gate discards the original content, so the marker goes into what replaces it.
	 */
	public function test_scroll_triggered_overlay_keeps_its_marker() {
		$this->createPopup(
			'Default overlay.',
			[
				'placement'    => 'center',
				'trigger_type' => 'scroll',
			]
		);
		$overlay_id = $this->create_opted_in_prompt(
			'Opted-in overlay.',
			[
				'placement'               => 'center',
				'trigger_type'            => 'scroll',
				'trigger_scroll_progress' => 40,
			]
		);
		$this->renderPost();

		self::assertStringContainsString( 'page-position-marker_' . Newspack_Popups_Model::canonize_popup_id( $overlay_id ), self::$post_content );
		self::assertStringContainsString( self::GATED_CONTENT, self::$post_content, 'The teaser and gate are left intact.' );
		self::assertStringContainsString( 'Opted-in overlay.', self::$post_content );
		self::assertStringNotContainsString( 'Default overlay.', self::$post_content );
	}

	/**
	 * An overlay placed by hand in the withheld part of the article loses its marker
	 * with the discarded content, so the marker is added back. The gate first renders
	 * the article to cut its teaser, so that is where the marker is first emitted.
	 */
	public function test_manual_only_overlay_in_the_withheld_content_keeps_its_marker() {
		$overlay_id = $this->create_opted_in_prompt(
			'Placed overlay.',
			[
				'placement'    => 'center',
				'manual_only'  => true,
				'trigger_type' => 'scroll',
			]
		);
		$shortcode = '[newspack-popup id="' . $overlay_id . '"]';
		add_filter( 'newspack_gate_content', 'do_shortcode' );
		$this->renderPost( '', $shortcode );
		apply_filters( 'newspack_gate_content', $shortcode );
		$content = apply_filters( 'the_content', $shortcode );

		self::assertSame( 1, substr_count( $content, 'id="page-position-marker_' . Newspack_Popups_Model::canonize_popup_id( $overlay_id ) . '"' ) );
	}

	/**
	 * An inline prompt placed by hand in the article stays out of the gate's teaser,
	 * where it would take the place of the free paragraphs.
	 */
	public function test_inline_prompt_stays_out_of_the_teaser() {
		$prompt_id = $this->create_opted_in_prompt( 'Placed prompt.', [ 'placement' => 'manual' ] );
		$shortcode = '[newspack-popup id="' . $prompt_id . '"]';
		add_filter( 'newspack_gate_content', 'do_shortcode' );
		$this->renderPost();

		self::assertSame( 'Free paragraph.', apply_filters( 'newspack_gate_content', $shortcode . 'Free paragraph.', get_post() ) );
		self::assertStringContainsString( 'Placed prompt.', apply_filters( 'newspack_gate_content', $shortcode ), 'It shows in the gate itself.' );
	}

	/**
	 * The option has no effect on a placement that a gate replaces, even if it was
	 * saved before the prompt moved to that placement.
	 */
	public function test_opt_in_is_ignored_for_a_placement_the_gate_replaces() {
		$prompt_id = $this->create_opted_in_prompt( 'Moved prompt.', [ 'placement' => 'inline' ] );
		$this->renderPost();

		self::assertSame( '', do_shortcode( '[newspack-popup id="' . $prompt_id . '"]' ) );
	}

	/**
	 * A metered article is locked in the browser, which reads the setting from the markup.
	 */
	public function test_markup_tells_the_browser_which_prompts_opted_in() {
		foreach ( [ 'above_header', 'center' ] as $placement ) {
			$default  = Newspack_Popups_Model::retrieve_popup_by_id( $this->createPopup( 'Default.', [ 'placement' => $placement ] ) );
			$opted_in = Newspack_Popups_Model::retrieve_popup_by_id( $this->create_opted_in_prompt( 'Opted in.', [ 'placement' => $placement ] ) );

			self::assertStringNotContainsString( 'data-show-on-gated-views', Newspack_Popups_Model::generate_popup( $default ) );
			self::assertStringContainsString( 'data-show-on-gated-views', Newspack_Popups_Model::generate_popup( $opted_in ) );
		}
	}

	/**
	 * Opting in lifts only the gate's block: any other reason to disable prompts still applies.
	 */
	public function test_opt_in_does_not_override_prompts_disabled_on_the_post() {
		$this->create_opted_in_prompt( 'Opted-in prompt.', [ 'placement' => 'above_header' ] );
		$this->renderPost();
		self::assertStringContainsString( 'Opted-in prompt.', self::get_above_header_markup() );

		update_post_meta( get_the_ID(), 'newspack_popups_has_disabled_popups', true );

		self::assertSame( '', self::get_above_header_markup() );
	}
}
