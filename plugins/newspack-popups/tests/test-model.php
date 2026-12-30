<?php
/**
 * Class Model Test
 *
 * @package Newspack_Popups
 */

/**
 * Model test case.
 */
class ModelTest extends WP_UnitTestCase {
	private static $popup_id = false; // phpcs:ignore Squiz.Commenting.VariableComment.Missing

	public static function wpSetUpBeforeClass() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		self::$popup_id = self::factory()->post->create(
			[
				'post_type'    => Newspack_Popups::NEWSPACK_POPUPS_CPT,
				'post_title'   => 'Platea fames',
				'post_content' => 'Faucibus placerat senectus.',
			]
		);
	}

	/**
	 * Test popup object creation.
	 */
	public function test_popup_object_creation() {
		$popup_object_default = Newspack_Popups_Model::create_popup_object( get_post( self::$popup_id ) );
		self::assertEquals(
			$popup_object_default['options'],
			[
				'background_color'               => '#FFFFFF',
				'hide_border'                    => false,
				'large_border'                   => false,
				'no_padding'                     => false,
				'frequency'                      => 'always',
				'frequency_max'                  => 0,
				'frequency_start'                => 0,
				'frequency_between'              => 0,
				'frequency_reset'                => 'month',
				'close_button_background_color'  => '#00000000',
				'enable_close_button_background' => false,
				'overlay_color'                  => '#000000',
				'overlay_opacity'                => '50',
				'overlay_size'                   => 'medium',
				'no_overlay_background'          => false,
				'manual_only'                    => false,
				'show_on_gated_views'            => false,
				'placement'                      => 'inline',
				'trigger_type'                   => 'scroll',
				'trigger_delay'                  => '3',
				'trigger_scroll_progress'        => '30',
				'trigger_blocks_count'           => 0,
				'archive_insertion_posts_count'  => 1,
				'archive_insertion_is_repeating' => false,
				'utm_suppression'                => null,
				'post_types'                     => [ 'post', 'page' ],
				'archive_page_types'             => [ 'home', 'category', 'tag', 'author', 'date', 'post-type', 'taxonomy' ],
				'additional_classes'             => '',
				'excluded_categories'            => [],
				'excluded_tags'                  => [],
			],
			'Default options are as expected.'
		);

		$popup_object = Newspack_Popups_Model::create_popup_object(
			get_post( self::$popup_id ),
			false,
			[
				'trigger_type'            => 'scroll',
				'trigger_scroll_progress' => '42',
			]
		);
		self::assertEquals(
			$popup_object['options']['trigger_scroll_progress'],
			'42',
			'Sets options when passed as argument.'
		);

		$popup_object_blocks_count_basis = Newspack_Popups_Model::create_popup_object(
			get_post( self::$popup_id ),
			false,
			[
				'trigger_type'         => 'blocks_count',
				'trigger_blocks_count' => '5',
			]
		);
		self::assertEquals(
			$popup_object_blocks_count_basis['options']['trigger_blocks_count'],
			'5',
			'Sets options when passed as argument.'
		);
	}

	/**
	 * Test popup markup generation.
	 */
	public function test_markup_generation() {
		Newspack_Popups_Model::set_popup_options(
			self::$popup_id,
			[
				'placement'    => 'center',
				'trigger_type' => 'time',
			]
		);

		$popup_object_default = Newspack_Popups_Model::create_popup_object( get_post( self::$popup_id ) );

		$dom = new DomDocument();
		@$dom->loadHTML( Newspack_Popups_Model::generate_popup( $popup_object_default ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$xpath = new DOMXpath( $dom );

		self::assertEquals(
			0,
			$xpath->query( '//*[starts-with(@id,"page-position-marker")]' )->length,
			'The page position marker is not output for a default (time-triggered) popup.'
		);

		$popup_object_with_just_scroll = Newspack_Popups_Model::create_popup_object(
			get_post( self::$popup_id ),
			false,
			[
				'placement'    => 'center',
				'trigger_type' => 'scroll',
			]
		);

		$dom = new DomDocument();
		@$dom->loadHTML( Newspack_Popups_Model::generate_popup( $popup_object_with_just_scroll ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$xpath = new DOMXpath( $dom );

		self::assertStringContainsString(
			'top: 0%',
			$xpath->query( '//*[starts-with(@id,"page-position-marker")]' )->item( 0 )->getAttribute( 'style' ),
			'The position marker is set at 0% by default.'
		);

		$popup_object_with_set_scroll_progress = Newspack_Popups_Model::create_popup_object(
			get_post( self::$popup_id ),
			false,
			[
				'placement'               => 'center',
				'trigger_type'            => 'scroll',
				'trigger_scroll_progress' => 42,
			]
		);

		$dom = new DomDocument();
		@$dom->loadHTML( Newspack_Popups_Model::generate_popup( $popup_object_with_set_scroll_progress ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$xpath = new DOMXpath( $dom );

		self::assertStringContainsString(
			'top: 42%',
			$xpath->query( '//*[starts-with(@id,"page-position-marker")]' )->item( 0 )->getAttribute( 'style' ),
			'The position marker is set at position passed in options.'
		);

		Newspack_Popups_Model::set_block_theme_override( false );
		try {
			foreach ( [ 'inline', 'center' ] as $placement ) {
				$popup_object_classic = Newspack_Popups_Model::create_popup_object(
					get_post( self::$popup_id ),
					false,
					[
						'placement'    => $placement,
						'trigger_type' => 'time',
					]
				);
				self::assertStringNotContainsString(
					'newspack-popup--block-theme',
					Newspack_Popups_Model::generate_popup( $popup_object_classic ),
					'Classic theme prompts do not get the block theme class.'
				);
			}
		} finally {
			Newspack_Popups_Model::set_block_theme_override( null );
		}

		Newspack_Popups_Model::set_block_theme_override( true );
		try {
			$popup_object_inline_block_theme = Newspack_Popups_Model::create_popup_object(
				get_post( self::$popup_id ),
				false,
				[
					'placement'    => 'inline',
					'trigger_type' => 'time',
				]
			);

			$dom = new DomDocument();
			@$dom->loadHTML( Newspack_Popups_Model::generate_popup( $popup_object_inline_block_theme ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$xpath = new DOMXpath( $dom );

			$inline_container = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " newspack-inline-popup ")]' )->item( 0 );
			self::assertNotNull(
				$inline_container,
				'Inline popup container is present for block theme.'
			);
			self::assertStringContainsString(
				'is-layout-constrained',
				$inline_container->getAttribute( 'class' ),
				'Inline popups receive block theme layout class.'
			);
			self::assertStringContainsString(
				'newspack-popup--block-theme',
				$inline_container->getAttribute( 'class' ),
				'Inline popups receive the block theme class.'
			);

			$popup_object_overlay_block_theme = Newspack_Popups_Model::create_popup_object(
				get_post( self::$popup_id ),
				false,
				[
					'placement'    => 'center',
					'trigger_type' => 'time',
				]
			);

			$dom = new DomDocument();
			@$dom->loadHTML( Newspack_Popups_Model::generate_popup( $popup_object_overlay_block_theme ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$xpath = new DOMXpath( $dom );

			$content = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " newspack-popup__content ")]' )->item( 0 );
			self::assertNotNull(
				$content,
				'Overlay popup content container is present for block theme.'
			);
			self::assertStringContainsString(
				'is-layout-flow',
				$content->getAttribute( 'class' ),
				'Overlay popup content receives block theme layout class.'
			);

			$lightbox = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " newspack-lightbox ")]' )->item( 0 );
			self::assertStringContainsString(
				'newspack-popup--block-theme',
				$lightbox->getAttribute( 'class' ),
				'Overlay popups receive the block theme class.'
			);

			$wrapper = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " newspack-popup-wrapper ")]' )->item( 0 );
			self::assertStringContainsString(
				'background-color:var(--wp--preset--color--base, #fff)',
				$wrapper->getAttribute( 'style' ),
				'An overlay on the default white takes the site background.'
			);
			$close = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " newspack-lightbox__close ")]' )->item( 0 );
			self::assertStringContainsString(
				'color: var(--wp--preset--color--contrast, #000)',
				$close->getAttribute( 'style' ),
				'The close icon follows the site text color.'
			);
			self::assertStringContainsString(
				'--newspack-popup-background: var(--wp--preset--color--base, #fff)',
				$close->getAttribute( 'style' ),
				'The close button takes the site background, so it stays readable over an image.'
			);

			$popup_object_yellow = Newspack_Popups_Model::create_popup_object(
				get_post( self::$popup_id ),
				false,
				[
					'placement'        => 'center',
					'trigger_type'     => 'time',
					'background_color' => '#FFE9A8',
				]
			);
			$dom = new DomDocument();
			@$dom->loadHTML( Newspack_Popups_Model::generate_popup( $popup_object_yellow ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$xpath = new DOMXpath( $dom );
			self::assertStringContainsString(
				'--newspack-popup-background: #FFE9A8',
				$xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " newspack-lightbox__close ")]' )->item( 0 )->getAttribute( 'style' ),
				'The close button takes the background chosen for the prompt.'
			);

			$popup_object_translucent_close = Newspack_Popups_Model::create_popup_object(
				get_post( self::$popup_id ),
				false,
				[
					'placement'                      => 'center',
					'trigger_type'                   => 'time',
					'enable_close_button_background' => true,
					'close_button_background_color'  => '#00000000',
				]
			);
			$dom = new DomDocument();
			@$dom->loadHTML( Newspack_Popups_Model::generate_popup( $popup_object_translucent_close ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$xpath       = new DOMXpath( $dom );
			$close_style = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " newspack-lightbox__close ")]' )->item( 0 )->getAttribute( 'style' );
			self::assertStringContainsString(
				'color: var(--wp--preset--color--contrast, #000)',
				$close_style,
				'A translucent close fill over the site background uses the site text color for its icon.'
			);
			self::assertStringContainsString(
				'--newspack-lightbox-close-bg-hover: color-mix(in oklab, currentcolor',
				$close_style,
				'Its hover state mixes the icon color, not a color computed against white.'
			);
			self::assertStringNotContainsString( '--newspack-popup-background', $close_style, 'A background set for the close button wins over the prompt\'s.' );
		} finally {
			Newspack_Popups_Model::set_block_theme_override( null );
		}
	}

	/**
	 * Placements covering the inline and overlay templates.
	 */
	public function container_placement_provider() {
		return [
			'inline'  => [ 'inline', 'newspack-inline-popup' ],
			'overlay' => [ 'center', 'newspack-lightbox' ],
		];
	}

	/**
	 * The prompt container is not a keyboard stop of its own, so keyboard and
	 * screen reader users land on the prompt's content instead of a blank button.
	 *
	 * @dataProvider container_placement_provider
	 *
	 * @param string $placement       Prompt placement.
	 * @param string $container_class Class that identifies the container.
	 */
	public function test_container_is_not_focusable( $placement, $container_class ) {
		$popup_object = Newspack_Popups_Model::create_popup_object(
			get_post( self::$popup_id ),
			false,
			[
				'placement'    => $placement,
				'trigger_type' => 'time',
			]
		);

		$dom = new DomDocument();
		@$dom->loadHTML( Newspack_Popups_Model::generate_popup( $popup_object ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$xpath = new DOMXpath( $dom );

		$container = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " ' . $container_class . ' ")]' )->item( 0 );
		self::assertNotNull( $container, 'The prompt container is present.' );
		self::assertNotSame( 'button', $container->getAttribute( 'role' ), 'The prompt container is not announced as a button.' );
		self::assertFalse( $container->hasAttribute( 'tabindex' ), 'The prompt container is not in the tab order.' );
	}

	/**
	 * The tappable overlay backdrop is a pointer target only. Keyboard and
	 * screen reader users dismiss the overlay with its labeled close button.
	 */
	public function test_overlay_backdrop_is_hidden_from_keyboard() {
		update_option( 'newspack_popups_dismiss_overlays_on_tap', true );
		$popup_object = Newspack_Popups_Model::create_popup_object(
			get_post( self::$popup_id ),
			false,
			[
				'placement'    => 'center',
				'trigger_type' => 'time',
			]
		);
		$markup = Newspack_Popups_Model::generate_popup( $popup_object );
		delete_option( 'newspack_popups_dismiss_overlays_on_tap' );

		$dom = new DomDocument();
		@$dom->loadHTML( $markup ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$xpath = new DOMXpath( $dom );

		$backdrop = $xpath->query( '//button[contains(concat(" ", normalize-space(@class), " "), " newspack-lightbox-overlay ")]' )->item( 0 );
		self::assertNotNull( $backdrop, 'The tappable backdrop is present.' );
		self::assertSame( '-1', $backdrop->getAttribute( 'tabindex' ), 'The backdrop is not in the tab order.' );
		self::assertSame( 'true', $backdrop->getAttribute( 'aria-hidden' ), 'The backdrop is hidden from screen readers.' );
	}

	/**
	 * Tests retrieve_popup_by_id
	 */
	public function test_retrieve_popup_by_id() {
		$popup = Newspack_Popups_Model::retrieve_popup_by_id( self::$popup_id );
		self::assertSame( self::$popup_id, $popup['id'], 'Unable to retrieve popup by id.' );

		$popup = Newspack_Popups_Model::retrieve_popup_by_id( self::$popup_id, true );
		self::assertSame( self::$popup_id, $popup['id'], 'Unable to retrieve popup by id.' );

		$popup = Newspack_Popups_Model::retrieve_popup_by_id( self::$popup_id, false, true );
		self::assertSame( self::$popup_id, $popup['id'], 'Unable to retrieve popup by id.' );

		$draf_prompt = self::factory()->post->create(
			[
				'post_type'    => Newspack_Popups::NEWSPACK_POPUPS_CPT,
				'post_title'   => 'Platea fames',
				'post_content' => 'Faucibus placerat senectus.',
				'post_status'  => 'draft',
			]
		);

		$popup = Newspack_Popups_Model::retrieve_popup_by_id( $draf_prompt );
		self::assertNull( $popup, 'Draft prompt should not be returned unless explictly required.' );

		$popup = Newspack_Popups_Model::retrieve_popup_by_id( $draf_prompt, false, true );
		self::assertNotNull( $popup, 'Unable to retrieve popup by id.' );
		self::assertSame( $draf_prompt, $popup['id'], 'Unable to retrieve popup by id.' );
	}

	/**
	 * Tests retrieve_preview_popup with a post id that does not resolve to a post.
	 *
	 * Production sites get hit with bot traffic carrying garbage `pp` query params,
	 * which previously fataled at `$post_object->ID = $post_id` when both
	 * wp_get_post_autosave() and get_post() returned null.
	 */
	public function test_retrieve_preview_popup_with_invalid_id() {
		self::assertNull(
			Newspack_Popups_Model::retrieve_preview_popup( 'definitely-not-a-post-id' ),
			'Invalid preview ids return null instead of fataling.'
		);
		self::assertNull(
			Newspack_Popups_Model::retrieve_preview_popup( 999999999 ),
			'Numeric ids that do not match any post return null.'
		);
	}

	/**
	 * Creates an autosave revision for a prompt with the given content and date.
	 *
	 * WordPress's wp_insert_post() sets a new post's post_modified to its post_date, so the
	 * date passed here also becomes the autosave's modified time — letting tests
	 * control autosave-vs-saved ordering deterministically without sleeping or
	 * writing to the database directly.
	 *
	 * @param int    $popup_id Parent prompt ID.
	 * @param string $content  Autosave post_content.
	 * @param string $date_gmt GMT datetime string for the autosave.
	 * @return int Autosave revision ID.
	 */
	private function create_autosave( $popup_id, $content, $date_gmt ) {
		return wp_insert_post(
			[
				'post_type'     => 'revision',
				'post_status'   => 'inherit',
				'post_parent'   => $popup_id,
				'post_name'     => "{$popup_id}-autosave-v1",
				'post_content'  => $content,
				'post_author'   => get_current_user_id(),
				'post_date'     => $date_gmt,
				'post_date_gmt' => $date_gmt,
			]
		);
	}

	/**
	 * NPPM-2940: after a full save, the editor's stale autosave can be OLDER
	 * than the saved post (Gutenberg's autosave() no-ops on a clean post). The
	 * preview must render the freshly-saved post, not the older autosave whose
	 * blocks were since removed.
	 */
	public function test_preview_prefers_saved_post_when_newer_than_autosave() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$popup_id = self::factory()->post->create(
			[
				'post_type'     => Newspack_Popups::NEWSPACK_POPUPS_CPT,
				'post_content'  => '<!-- wp:paragraph --><p>Kept body.</p><!-- /wp:paragraph -->',
				'post_date'     => '2021-01-02 00:00:00',
				'post_date_gmt' => '2021-01-02 00:00:00',
			]
		);

		$this->create_autosave(
			$popup_id,
			'<!-- wp:heading --><h3>Removed heading</h3><!-- /wp:heading --><!-- wp:paragraph --><p>Kept body.</p><!-- /wp:paragraph -->',
			'2021-01-01 00:00:00'
		);

		$preview = Newspack_Popups_Model::retrieve_preview_popup( $popup_id );
		self::assertStringNotContainsString(
			'Removed heading',
			$preview['content'],
			'Preview must render the freshly-saved post, not a stale (older) autosave whose block was removed (NPPM-2940).'
		);
	}

	/**
	 * Guard the normal preview flow: while the editor has unsaved changes the
	 * autosave is NEWER than the saved post, so the preview must show it.
	 */
	public function test_preview_uses_autosave_when_newer_than_saved_post() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$popup_id = self::factory()->post->create(
			[
				'post_type'     => Newspack_Popups::NEWSPACK_POPUPS_CPT,
				'post_content'  => '<!-- wp:paragraph --><p>Saved body.</p><!-- /wp:paragraph -->',
				'post_date'     => '2021-01-01 00:00:00',
				'post_date_gmt' => '2021-01-01 00:00:00',
			]
		);

		$this->create_autosave(
			$popup_id,
			'<!-- wp:paragraph --><p>Unsaved edit.</p><!-- /wp:paragraph -->',
			'2021-01-02 00:00:00'
		);

		$preview = Newspack_Popups_Model::retrieve_preview_popup( $popup_id );
		self::assertStringContainsString(
			'Unsaved edit.',
			$preview['content'],
			'Preview must render the newer autosave so editors see their unsaved changes.'
		);
	}

	/**
	 * NPPM-2940 boundary: when the autosave and the saved post share the same
	 * (one-second-resolution) post_modified_gmt, the saved post wins. Preferring
	 * the saved post on a tie is the conservative choice — it can never resurface
	 * removed-then-saved content, which is the bug this fix targets.
	 */
	public function test_preview_prefers_saved_post_on_timestamp_tie() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$popup_id = self::factory()->post->create(
			[
				'post_type'     => Newspack_Popups::NEWSPACK_POPUPS_CPT,
				'post_content'  => '<!-- wp:paragraph --><p>Saved tie body.</p><!-- /wp:paragraph -->',
				'post_date'     => '2021-01-01 00:00:00',
				'post_date_gmt' => '2021-01-01 00:00:00',
			]
		);

		$this->create_autosave(
			$popup_id,
			'<!-- wp:heading --><h3>Tie autosave heading</h3><!-- /wp:heading -->',
			'2021-01-01 00:00:00'
		);

		$preview = Newspack_Popups_Model::retrieve_preview_popup( $popup_id );
		self::assertStringContainsString(
			'Saved tie body.',
			$preview['content'],
			'On an equal post_modified_gmt tie, the preview must render the saved post.'
		);
		self::assertStringNotContainsString(
			'Tie autosave heading',
			$preview['content'],
			'On a tie the autosave must not win, to avoid resurfacing removed-then-saved content (NPPM-2940).'
		);
	}

	/**
	 * An orphaned autosave — one whose saved post no longer resolves — yields no
	 * preview. The post-type gate runs first and cannot confirm a missing post is
	 * a prompt, so it denies before the autosave fallback is reached. The gate is
	 * the stronger claim of the two and deliberately wins here.
	 */
	public function test_preview_denies_orphan_autosave_without_saved_post() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		// Advance the auto-increment, then target an id with no corresponding post.
		$existing_id = self::factory()->post->create( [ 'post_type' => Newspack_Popups::NEWSPACK_POPUPS_CPT ] );
		$ghost_id    = $existing_id + 100000;

		$this->create_autosave(
			$ghost_id,
			'<!-- wp:paragraph --><p>Orphan autosave body.</p><!-- /wp:paragraph -->',
			'2021-01-01 00:00:00'
		);

		self::assertNull( get_post( $ghost_id ), 'Precondition: the saved post must not resolve.' );

		self::assertNull(
			Newspack_Popups_Model::retrieve_preview_popup( $ghost_id ),
			'A prompt whose saved post is gone cannot be confirmed as a prompt, so no preview is rendered.'
		);
	}

	/**
	 * The common case: a saved prompt with no autosave at all. wp_get_post_autosave()
	 * returns false, so the preview renders the saved post unconditionally.
	 */
	public function test_preview_uses_saved_post_when_no_autosave_exists() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$popup_id = self::factory()->post->create(
			[
				'post_type'    => Newspack_Popups::NEWSPACK_POPUPS_CPT,
				'post_content' => '<!-- wp:paragraph --><p>Saved body.</p><!-- /wp:paragraph -->',
			]
		);
		self::assertFalse( wp_get_post_autosave( $popup_id ), 'Precondition: the prompt must have no autosave.' );

		$preview = Newspack_Popups_Model::retrieve_preview_popup( $popup_id );
		self::assertStringContainsString(
			'Saved body.',
			$preview['content'],
			'With no autosave, the preview must render the saved post.'
		);
	}

	/**
	 * A preview should only load the prompts CPT, not arbitrary post types.
	 */
	public function test_retrieve_preview_popup_denies_non_prompt_post_type() {
		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin_id );
		$draft_id = self::factory()->post->create(
			[
				'post_type'    => 'post',
				'post_status'  => 'draft',
				'post_content' => 'Unpublished draft body.',
			]
		);
		self::assertNull(
			Newspack_Popups_Model::retrieve_preview_popup( $draft_id ),
			'A preview must not load a non-prompt post, even for an admin.'
		);
	}

	/**
	 * A user who can manage prompts can still preview a prompt draft.
	 */
	public function test_retrieve_preview_popup_allows_admin_for_prompt() {
		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin_id );
		$popup_id = self::factory()->post->create(
			[
				'post_type'    => Newspack_Popups::NEWSPACK_POPUPS_CPT,
				'post_status'  => 'draft',
				'post_content' => 'Prompt draft body.',
			]
		);
		self::assertNotNull(
			Newspack_Popups_Model::retrieve_preview_popup( $popup_id ),
			'A user who can manage prompts must be able to preview a prompt draft.'
		);
	}

	/**
	 * A logged-out visitor must not preview an unpublished prompt.
	 *
	 * Isolates the capability gate: the post is the prompts CPT, so only the
	 * capability check (not the post-type check) can deny it.
	 */
	public function test_retrieve_preview_popup_denies_logged_out_user_for_prompt() {
		wp_set_current_user( 0 );
		$prompt_id = self::factory()->post->create(
			[
				'post_type'    => Newspack_Popups::NEWSPACK_POPUPS_CPT,
				'post_status'  => 'draft',
				'post_content' => 'Unpublished prompt body.',
			]
		);
		self::assertNull(
			Newspack_Popups_Model::retrieve_preview_popup( $prompt_id ),
			'A logged-out visitor must not be able to preview an unpublished prompt.'
		);
	}

	/**
	 * A non-admin-role user who can manage prompts can still preview a prompt draft.
	 */
	public function test_retrieve_preview_popup_allows_non_admin_prompt_manager() {
		$editor_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor_id );
		$prompt_id = self::factory()->post->create(
			[
				'post_type'    => Newspack_Popups::NEWSPACK_POPUPS_CPT,
				'post_status'  => 'draft',
				'post_content' => 'Prompt draft body.',
			]
		);
		self::assertNotNull(
			Newspack_Popups_Model::retrieve_preview_popup( $prompt_id ),
			'A non-admin user who can manage prompts must be able to preview a prompt draft.'
		);
	}

	/**
	 * Tests that an invalid `pp` query param does not produce a popup list with null entries,
	 * which would cascade to "Trying to access array offset on null" warnings downstream.
	 */
	public function test_popups_for_post_with_invalid_preview_id() {
		$_GET['pp'] = 'definitely-not-a-post-id';
		try {
			self::assertSame(
				[],
				Newspack_Popups_Inserter::popups_for_post(),
				'Invalid preview ids result in an empty popup list, not [ null ].'
			);
		} finally {
			unset( $_GET['pp'] );
		}
	}

	/**
	 * Tests fetching default settings.
	 */
	public function test_settings() {
		\delete_option( 'newspack_popups_mc_donor_merge_field' );
		$setting = Newspack_Popups_Settings::get_setting( 'newspack_popups_mc_donor_merge_field' );

		self::assertSame( $setting, 'DONAT' );
	}

	/**
	 * Close button icon colors, as [ fill, prompt background, expected icon ].
	 */
	public function close_button_icon_color_data() {
		return [
			'transparent fill on white prompt' => [ '#00000000', '#FFFFFF', '#000' ],
			'transparent fill on black prompt' => [ '#00000000', '#000000', '#fff' ],
			'half-transparent red on white'    => [ '#ff000080', '#FFFFFF', '#000' ],
			'opaque black'                     => [ '#000000', '#FFFFFF', '#fff' ],
			'mid grey'                         => [ '#808080', '#FFFFFF', '#fff' ],
			'dark blue'                        => [ '#2271b1', '#FFFFFF', '#fff' ],
			'invalid fill'                     => [ 'red', '#000000', '#fff' ],
			'orange: white reads better'       => [ '#e65100', '#FFFFFF', '#fff' ],
			'blue'                             => [ '#3366cc', '#FFFFFF', '#fff' ],
			'red: white despite a lower ratio' => [ '#dd3333', '#FFFFFF', '#fff' ],
		];
	}

	/**
	 * Prompt text colors, as [ background, expected text ].
	 */
	public function foreground_color_for_background_data() {
		return [
			'black'      => [ '#000000', '#fff' ],
			'white'      => [ '#ffffff', '#000' ],
			'light grey' => [ '#f0f0f0', '#000' ],
			'yellow'     => [ '#ffcc00', '#000' ],
			'green'      => [ '#178f15', '#fff' ],
			'blue'       => [ '#3366cc', '#fff' ],
			'red'        => [ '#dd3333', '#fff' ],
			'orange'     => [ '#e65100', '#fff' ],
			'shorthand'  => [ '#fff', '#000' ],
			'uppercase'  => [ '#E65100', '#fff' ],
			'invalid'    => [ 'nonsense', '#000' ],
			'four digit' => [ '#0008', '#000' ],
			'with alpha' => [ '#3366ccff', '#fff' ],
			'no hash'    => [ '3366cc', '#fff' ],
		];
	}

	/**
	 * Tests the prompt text color is whichever of black or white reads better by APCA.
	 *
	 * @dataProvider foreground_color_for_background_data
	 *
	 * @param string $background Prompt background.
	 * @param string $expected   Expected text color.
	 */
	public function test_foreground_color_for_background( $background, $expected ) {
		self::assertSame( $expected, Newspack_Popups_Model::foreground_color_for_background( $background ) );
	}

	/**
	 * Prompt backgrounds, as [ block theme, placement, background, follows the site ].
	 */
	public function uses_site_background_data() {
		return [
			'block theme overlay on default white' => [ true, 'center', '#FFFFFF', true ],
			'block theme overlay on lowercase'     => [ true, 'bottom', '#ffffff', true ],
			'block theme overlay on shorthand'     => [ true, 'center', '#fff', true ],
			'block theme overlay on custom color'  => [ true, 'center', '#f0f0f0', false ],
			'block theme overlay on black'         => [ true, 'center', '#000000', false ],
			'block theme inline on white'          => [ true, 'inline', '#FFFFFF', false ],
			'classic overlay on white'             => [ false, 'center', '#FFFFFF', false ],
		];
	}

	/**
	 * Tests that only block theme overlays on the default white follow the site's colors.
	 *
	 * @dataProvider uses_site_background_data
	 *
	 * @param bool   $is_block_theme Whether a block theme is active.
	 * @param string $placement      Prompt placement.
	 * @param string $background     Prompt background.
	 * @param bool   $expected       Whether the prompt follows the site's background.
	 */
	public function test_uses_site_background( $is_block_theme, $placement, $background, $expected ) {
		$popup = [
			'options' => [
				'placement'        => $placement,
				'background_color' => $background,
			],
		];
		Newspack_Popups_Model::set_block_theme_override( $is_block_theme );
		add_filter( 'newspack_ui_theme_style_active', '__return_true' );
		try {
			self::assertSame( $expected, Newspack_Popups_Model::uses_site_background( $popup ) );
			if ( $expected ) {
				self::assertSame(
					'background-color:var(--wp--preset--color--base, #fff);color:var(--wp--preset--color--contrast, #000)',
					Newspack_Popups_Model::container_style( $popup )
				);
			} else {
				self::assertStringStartsWith( 'background-color:' . $background . ';', Newspack_Popups_Model::container_style( $popup ) );
			}
		} finally {
			remove_filter( 'newspack_ui_theme_style_active', '__return_true' );
			Newspack_Popups_Model::set_block_theme_override( null );
		}
	}

	/**
	 * Tests that a block theme without the newspack-ui Theme style keeps the prompt's own background.
	 */
	public function test_uses_site_background_requires_theme_style() {
		$popup = [
			'options' => [
				'placement'        => 'center',
				'background_color' => '#FFFFFF',
			],
		];
		if ( ! class_exists( '\\Newspack\\Newspack_UI_Theme_Style' ) ) {
			eval( 'namespace Newspack; class Newspack_UI_Theme_Style { public static function is_active() { return (bool) \apply_filters( "newspack_ui_theme_style_active", false ); } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
		}
		Newspack_Popups_Model::set_block_theme_override( true );
		add_filter( 'newspack_ui_theme_style_active', '__return_false' );
		try {
			self::assertFalse( Newspack_Popups_Model::site_background_available() );
			self::assertFalse( Newspack_Popups_Model::uses_site_background( $popup ) );
			self::assertStringStartsWith( 'background-color:#FFFFFF;', Newspack_Popups_Model::container_style( $popup ) );
		} finally {
			remove_filter( 'newspack_ui_theme_style_active', '__return_false' );
			Newspack_Popups_Model::set_block_theme_override( null );
		}
	}

	/**
	 * Tests that the close button icon contrasts with its fill as painted over the prompt.
	 *
	 * @dataProvider close_button_icon_color_data
	 *
	 * @param string $fill       Close button fill.
	 * @param string $background Prompt background.
	 * @param string $expected   Expected icon color.
	 */
	public function test_close_button_icon_color( $fill, $background, $expected ) {
		self::assertSame( $expected, Newspack_Popups_Model::close_button_icon_color( $fill, $background ) );
	}

	/**
	 * Close button fills, as [ fill, prompt background, hover, press ].
	 */
	public function close_button_state_colors_data() {
		return [
			'black lifts to the floor'         => [ '#000000', '#FFFFFF', '#222222', '#484848' ],
			'theme contrast, like newspack-ui' => [ '#1E1E1E', '#FFFFFF', '#3a3a3a', '#4f4f4f' ],
			'dark blue darkens'                => [ '#003DA5', '#FFFFFF', '#002f84', '#00266f' ],
			'cleared fill on a dark prompt'    => [ '#00000000', '#000000', 'color-mix(in oklab, currentcolor 25%, var(--newspack-lightbox-close-bg))', 'color-mix(in oklab, currentcolor 40%, var(--newspack-lightbox-close-bg))' ],
			'white darkens'                    => [ '#FFFFFF', '#FFFFFF', '#cecece', '#aeaeae' ],
		];
	}

	/**
	 * Tests that a near-black fill lightens like newspack-ui's dark button, any other fill darkens like a button, and a translucent near-black fill lifts toward the icon without turning opaque.
	 *
	 * @dataProvider close_button_state_colors_data
	 *
	 * @param string $fill       Close button fill.
	 * @param string $background Prompt background.
	 * @param string $hover      Expected hover fill.
	 * @param string $pressed    Expected press fill.
	 */
	public function test_close_button_state_colors( $fill, $background, $hover, $pressed ) {
		self::assertSame(
			[
				'hover'   => $hover,
				'pressed' => $pressed,
			],
			Newspack_Popups_Model::close_button_state_colors( $fill, $background )
		);
	}

	/**
	 * An invalid fill, or a translucent one that is not near-black, gets no state colors, so the stylesheet's own mix applies.
	 */
	public function test_invalid_or_translucent_close_button_fill_has_no_state_colors() {
		self::assertNull( Newspack_Popups_Model::close_button_state_colors( 'red', '#FFFFFF' ) );
		self::assertNull( Newspack_Popups_Model::close_button_state_colors( '#00000080', '#FFFFFF' ) );
		self::assertNull( Newspack_Popups_Model::close_button_state_colors( '#00000000', '#FFFFFF' ) );
	}

	/**
	 * Neutral near-black fills lighten on hover, while dark accents such as navy darken, as the APCA cut-off decides.
	 */
	public function test_close_button_lightens_neutral_near_black_and_darkens_dark_accents() {
		$below = Newspack_Popups_Model::close_button_state_colors( '#262626', '#FFFFFF' );
		$above = Newspack_Popups_Model::close_button_state_colors( '#282828', '#FFFFFF' );
		$navy  = Newspack_Popups_Model::close_button_state_colors( '#000080', '#FFFFFF' );
		self::assertGreaterThan( 0x26, hexdec( substr( $below['hover'], 1, 2 ) ) );
		self::assertLessThan( 0x28, hexdec( substr( $above['hover'], 1, 2 ) ) );
		self::assertLessThan( 0x80, hexdec( substr( $navy['hover'], 5, 2 ) ) );
	}

	/**
	 * The extra large sizes are offered on block themes only, but always validate.
	 */
	public function test_extra_large_sizes_offered_on_block_themes_only() {
		$values = function ( $options ) {
			return array_column( $options, 'value' );
		};
		try {
			Newspack_Popups_Model::set_block_theme_override( true );
			self::assertSame(
				[ 'x-small', 'small', 'medium', 'large', 'x-large', 'xx-large', 'full-width' ],
				$values( Newspack_Popups_Model::get_popup_size_options() )
			);

			Newspack_Popups_Model::set_block_theme_override( false );
			self::assertSame(
				[ 'x-small', 'small', 'medium', 'large', 'full-width' ],
				$values( Newspack_Popups_Model::get_popup_size_options() )
			);
			self::assertContains( 'x-large', $values( Newspack_Popups_Model::get_popup_size_options( true ) ) );
			self::assertContains( 'xx-large', $values( Newspack_Popups_Model::get_popup_size_options( true ) ) );
		} finally {
			Newspack_Popups_Model::set_block_theme_override( null );
		}
	}
}
