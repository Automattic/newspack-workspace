<?php
/**
 * Block stand-in tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Block_Fallbacks;

/**
 * Tests the stand-ins for plugin blocks used in the theme's markup.
 */
class Test_Block_Fallbacks extends WP_UnitTestCase {
	/**
	 * Where each stand-in's real block.json lives, relative to the plugins directory.
	 */
	const REAL_METADATA = [
		'newspack-ads/ad-slot'                     => 'newspack-ads/src/blocks/ad-slot/block.json',
		'newspack/site-logo'                       => 'newspack-plugin/src/blocks/site-logo/block.json',
		'newspack/byline'                          => 'newspack-plugin/src/blocks/byline/block.json',
		'newspack/avatar'                          => 'newspack-plugin/src/blocks/avatar/block.json',
		'newspack-blocks/author-profile'           => 'newspack-plugin/src/blocks/author-profile/block.json',
		'newspack/overlay-search'                  => 'newspack-plugin/src/blocks/overlay-search/block.json',
		'newspack/copyright'                       => 'newspack-plugin/src/blocks/copyright/block.json',
		'newspack/featured-image-caption'          => 'newspack-plugin/src/blocks/featured-image-caption/block.json',
		'newspack/my-account-button'               => 'newspack-plugin/src/blocks/my-account-button/block.json',
		'newspack/color-scheme-switch'             => 'newspack-plugin/src/blocks/color-scheme-switch/block.json',
		'newspack/comments-panel'                  => 'newspack-plugin/src/blocks/comments-panel/block.json',
		'newspack/comments-panel-trigger'          => 'newspack-plugin/src/blocks/comments-panel/trigger/block.json',
		'newspack/comments-panel-content'          => 'newspack-plugin/src/blocks/comments-panel/content/block.json',
		'newspack/overlay-menu'                    => 'newspack-plugin/src/blocks/overlay-menu/block.json',
		'newspack/overlay-menu-trigger'            => 'newspack-plugin/src/blocks/overlay-menu/trigger/block.json',
		'newspack/overlay-menu-panel'              => 'newspack-plugin/src/blocks/overlay-menu/panel/block.json',
		'newspack/responsive-container'            => 'newspack-plugin/src/blocks/responsive-container/block.json',
		'newspack/responsive-container-breakpoint' => 'newspack-plugin/src/blocks/responsive-container/breakpoint/block.json',
		'newspack-blocks/homepage-articles'        => 'newspack-content-blocks/src/blocks/homepage-articles/block.json',
		'newspack-blocks/content-loop'             => 'newspack-content-blocks/src/blocks/content-loop/block.json',
		'newspack-blocks/content-loop-item'        => 'newspack-content-blocks/src/blocks/content-loop-item/block.json',
		'newspack-blocks/content-loop-load-more'   => 'newspack-content-blocks/src/blocks/content-loop-load-more/block.json',
		'newspack-blocks/content-loop-sponsor'     => 'newspack-content-blocks/src/blocks/content-loop-sponsor/block.json',
		'newspack-blocks/content-loop-tag-labels'  => 'newspack-content-blocks/src/blocks/content-loop-tag-labels/block.json',
		'newspack-blocks/donate'                   => 'newspack-plugin/src/blocks/donate/block.json',
		'newspack-newsletters/subscribe'           => 'newspack-newsletters/src/blocks/subscribe/block.json',
	];

	/**
	 * Unregister the stand-ins, then register them again, so each test starts from the theme's state.
	 *
	 * @return string[] Names of the stand-ins registered.
	 */
	private function reregister() {
		foreach ( Block_Fallbacks::get_names() as $name ) {
			if ( WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
				unregister_block_type( $name );
			}
		}
		$registered = Block_Fallbacks::register_blocks();
		WP_Block_Supports::init();
		return $registered;
	}

	/**
	 * Restore the stand-ins and the site logo for the other tests.
	 */
	public function tear_down() {
		remove_theme_mod( 'custom_logo' );
		$this->reregister();
		parent::tear_down();
	}

	/**
	 * Render the markup of a pattern file.
	 *
	 * @param string $path Path under patterns/.
	 * @return string Pattern markup.
	 */
	private function pattern_markup( $path ) {
		ob_start();
		include dirname( __DIR__ ) . '/patterns/' . $path;
		return (string) ob_get_clean();
	}

	/**
	 * Render a block with a post in its context, as a post template would.
	 *
	 * @param string $markup  Block markup.
	 * @param int    $post_id Post ID.
	 * @return string Rendered block.
	 */
	private function render_with_post( $markup, $post_id ) {
		$parsed = parse_blocks( $markup )[0];
		return ( new WP_Block(
			$parsed,
			[
				'postId'   => $post_id,
				'postType' => 'post',
			]
		) )->render();
	}

	/**
	 * Every stand-in is registered when its plugin hasn't registered the block.
	 */
	public function test_registers_every_missing_block() {
		$registered = $this->reregister();

		$this->assertEqualSets( Block_Fallbacks::get_names(), $registered );
		// newspack-plugin's collections tell the Content Loop stand-in from the real block by this handle.
		$this->assertContains( Block_Fallbacks::SCRIPT_HANDLE, WP_Block_Type_Registry::get_instance()->get_registered( 'newspack-blocks/homepage-articles' )->editor_script_handles );
		if ( is_readable( get_theme_file_path( 'dist/block-fallbacks-editor.asset.php' ) ) ) {
			$this->assertTrue( wp_script_is( Block_Fallbacks::SCRIPT_HANDLE, 'registered' ) );
		}
	}

	/**
	 * A box with nothing but a heading and the sign-up form goes when the form prints nothing,
	 * as a stand-in or without a list, and any other group stays.
	 */
	public function test_sign_up_box_goes_with_its_form() {
		$box = '<!-- wp:group --><div class="wp-block-group"><!-- wp:heading --><h2 class="wp-block-heading">By email</h2><!-- /wp:heading --><!-- wp:newspack-newsletters/subscribe /-->%s</div><!-- /wp:group -->';

		$this->assertTrue( Block_Fallbacks::is_stand_in( 'newspack-newsletters/subscribe' ) );
		$this->assertSame( '', do_blocks( sprintf( $box, '' ) ) );
		$this->assertStringContainsString( 'By email', do_blocks( sprintf( $box, '<!-- wp:paragraph --><p>We never share it.</p><!-- /wp:paragraph -->' ) ) );
		$this->assertStringContainsString( 'By email', do_blocks( sprintf( $box, '<!-- wp:buttons --><div class="wp-block-buttons"></div><!-- /wp:buttons -->' ) ) );

		$prints = '';
		unregister_block_type( 'newspack-newsletters/subscribe' );
		register_block_type(
			'newspack-newsletters/subscribe',
			[
				'render_callback' => function () use ( &$prints ) {
					return $prints;
				},
			]
		);
		$this->assertSame( '', do_blocks( sprintf( $box, '' ) ) );

		$prints = '<div class="wp-block-newspack-newsletters-subscribe"><form></form></div>';
		$this->assertStringContainsString( 'By email', do_blocks( sprintf( $box, '' ) ) );
	}

	/**
	 * A box made for the donation form goes when there is nothing to click in it, and any other group stays.
	 */
	public function test_donation_box_goes_without_a_way_to_give() {
		$box  = '<!-- wp:group --><div class="wp-block-group"><!-- wp:heading --><h2 class="wp-block-heading">Give</h2><!-- /wp:heading --><!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>%s</p><!-- /wp:paragraph --><!-- wp:newspack-blocks/donate /--></div><!-- /wp:group -->%s</div><!-- /wp:group -->';
		$more = '<!-- wp:paragraph --><p>By check.</p><!-- /wp:paragraph -->';

		$this->assertSame( '', do_blocks( sprintf( $box, 'Any size helps.', '' ) ) );
		$this->assertStringContainsString( 'Give', do_blocks( sprintf( $box, 'Any size helps.', $more ) ) );
		$this->assertStringContainsString( 'Give', do_blocks( sprintf( $box, '<a href="https://example.com/">Give here</a>', '' ) ) );

		update_option( 'newspack_donation_page_id', self::factory()->post->create( [ 'post_type' => 'page' ] ) );
		$this->assertStringContainsString( 'Give', do_blocks( sprintf( $box, 'Any size helps.', '' ) ) );
	}

	/**
	 * The real block wins when its plugin registers it first.
	 */
	public function test_real_block_wins() {
		unregister_block_type( 'newspack-ads/ad-slot' );
		register_block_type(
			'newspack-ads/ad-slot',
			[
				'render_callback' => function () {
					return 'real ad slot';
				},
			]
		);

		$this->assertNotContains( 'newspack-ads/ad-slot', Block_Fallbacks::register_blocks() );
		$this->assertSame( 'real ad slot', do_blocks( '<!-- wp:newspack-ads/ad-slot {"placement":"sticky"} /-->' ) );
	}

	/**
	 * Each stand-in keeps the real block's attributes and supports, so an editor save keeps them.
	 */
	public function test_metadata_matches_real_blocks() {
		$plugins = dirname( __DIR__, 3 ) . '/plugins';
		if ( ! is_dir( $plugins . '/newspack-plugin' ) ) {
			$plugins = '/newspack-plugins';
		}
		if ( ! is_dir( $plugins . '/newspack-plugin' ) ) {
			$this->markTestSkipped( 'The plugins are not checked out next to the theme.' );
		}

		$this->assertEqualSets( Block_Fallbacks::get_names(), array_keys( self::REAL_METADATA ) );

		$ignored = [
			'inserter' => true,
			'reusable' => true,
		];
		foreach ( self::REAL_METADATA as $name => $path ) {
			$real  = wp_json_file_decode( $plugins . '/' . $path, [ 'associative' => true ] );
			$stand = wp_json_file_decode( Block_Fallbacks::get_metadata_file( $name ), [ 'associative' => true ] );

			$this->assertSame( $name, $stand['name'], $name );
			$this->assertSame( $real['attributes'] ?? [], $stand['attributes'] ?? [], $name );
			$this->assertSame( $real['usesContext'] ?? null, $stand['usesContext'] ?? null, $name );
			$this->assertSame( $real['parent'] ?? null, $stand['parent'] ?? null, $name );
			if ( isset( $real['supports'] ) ) {
				$this->assertSame( array_diff_key( $real['supports'], $ignored ), array_diff_key( $stand['supports'], $ignored ), $name );
			}
		}
	}

	/**
	 * Blocks with no core equivalent render nothing, not even a wrapper carrying their spacing.
	 */
	public function test_blocks_without_core_equivalent_render_nothing() {
		$markup = '<!-- wp:newspack-ads/ad-slot {"placement":"global_below_header","style":{"spacing":{"margin":{"top":"var:preset|spacing|30"}}}} /-->'
			. '<!-- wp:newspack/my-account-button /-->'
			. '<!-- wp:newspack/color-scheme-switch /-->'
			. '<!-- wp:newspack-blocks/homepage-articles {"postsToShow":4} /-->'
			. '<!-- wp:newspack/overlay-menu --><div class="wp-block-newspack-overlay-menu">'
			. '<!-- wp:newspack/overlay-menu-trigger {"triggerText":"Open menu"} /-->'
			. '<!-- wp:newspack/overlay-menu-panel --><div class="wp-block-newspack-overlay-menu-panel"><!-- wp:paragraph --><p>Menu links</p><!-- /wp:paragraph --></div><!-- /wp:newspack/overlay-menu-panel -->'
			. '</div><!-- /wp:newspack/overlay-menu -->';

		$this->assertSame( '', do_blocks( $markup ) );
	}

	/**
	 * The responsive container renders the desktop blocks only, as the header and footer use it.
	 */
	public function test_responsive_container_renders_desktop_blocks() {
		$markup = '<!-- wp:newspack/responsive-container --><div class="wp-block-newspack-responsive-container newspack-responsive-container">'
			. '<!-- wp:newspack/responsive-container-breakpoint {"view":"mobile"} --><div class="wp-block-newspack-responsive-container-breakpoint newspack-responsive-container-breakpoint--mobile"><!-- wp:paragraph --><p>Mobile header</p><!-- /wp:paragraph --></div><!-- /wp:newspack/responsive-container-breakpoint -->'
			. '<!-- wp:newspack/responsive-container-breakpoint --><div class="wp-block-newspack-responsive-container-breakpoint newspack-responsive-container-breakpoint--desktop"><!-- wp:paragraph --><p>Desktop header</p><!-- /wp:paragraph --></div><!-- /wp:newspack/responsive-container-breakpoint -->'
			. '</div><!-- /wp:newspack/responsive-container -->';

		$output = do_blocks( $markup );

		$this->assertStringContainsString( 'Desktop header', $output );
		$this->assertStringNotContainsString( 'Mobile header', $output );
		$this->assertStringNotContainsString( 'breakpoint--mobile', $output );
	}

	/**
	 * The comments panel shows the comments in place, without its button.
	 */
	public function test_comments_panel_renders_comments_in_place() {
		$markup = '<!-- wp:newspack/comments-panel -->'
			. '<!-- wp:newspack/comments-panel-trigger {"triggerText":"Open comments"} /-->'
			. '<!-- wp:newspack/comments-panel-content --><!-- wp:paragraph --><p>The comments</p><!-- /wp:paragraph --><!-- /wp:newspack/comments-panel-content -->'
			. '<!-- /wp:newspack/comments-panel -->';

		$output = do_blocks( $markup );

		$this->assertStringContainsString( 'The comments', $output );
		$this->assertStringNotContainsString( 'Open comments', $output );
	}

	/**
	 * The donation form becomes a button to the donation page, and nothing while that page isn't published.
	 */
	public function test_donate_links_to_published_donation_page() {
		$page_id = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'draft',
			]
		);

		$this->assertSame( '', do_blocks( '<!-- wp:newspack-blocks/donate /-->' ) );
		update_option( 'newspack_donation_page_id', $page_id );
		$this->assertSame( '', do_blocks( '<!-- wp:newspack-blocks/donate /-->' ) );

		wp_publish_post( $page_id );
		$output = do_blocks( '<!-- wp:newspack-blocks/donate /-->' );
		$this->assertStringContainsString( 'wp-block-button__link', $output );
		$this->assertStringContainsString( 'href="' . esc_url( get_permalink( $page_id ) ) . '"', $output );
	}

	/**
	 * Post blocks show the post's author, avatar and featured image caption through core.
	 */
	public function test_post_blocks_render_core_equivalents() {
		$author_id = self::factory()->user->create( [ 'display_name' => 'Pat Reporter' ] );
		$post_id   = self::factory()->post->create( [ 'post_author' => $author_id ] );
		$image_id  = self::factory()->attachment->create( [ 'post_excerpt' => 'A harbor at dawn' ] );
		update_post_meta( $post_id, '_thumbnail_id', $image_id );

		$byline  = $this->render_with_post( '<!-- wp:newspack/byline {"fontSize":"x-small"} /-->', $post_id );
		$avatar  = $this->render_with_post( '<!-- wp:newspack/avatar {"size":24,"linkToAuthorArchive":true} /-->', $post_id );
		$caption = $this->render_with_post( '<!-- wp:newspack/featured-image-caption /-->', $post_id );

		$this->assertStringContainsString( 'wp-block-post-author', $byline );
		$this->assertStringContainsString( 'has-x-small-font-size', $byline );
		$this->assertStringContainsString( '>By</p>', $byline );
		$this->assertStringContainsString( 'href="' . esc_url( get_author_posts_url( $author_id ) ) . '"', $byline );
		$this->assertStringContainsString( 'Pat Reporter', $byline );
		$this->assertStringContainsString( 'wp-block-avatar', $avatar );
		$this->assertStringContainsString( 'avatar-24', $avatar );
		$this->assertStringContainsString( 'A harbor at dawn', $caption );
	}

	/**
	 * On an author archive the author profile shows the archive's author, even for a post in context.
	 */
	public function test_author_profile_shows_archive_author() {
		$author_id = self::factory()->user->create(
			[
				'display_name' => 'Sam Columnist',
				'description'  => 'Writes about city hall.',
			]
		);
		$other_id  = self::factory()->user->create( [ 'display_name' => 'Other Writer' ] );
		$post_id   = self::factory()->post->create( [ 'post_author' => $other_id ] );
		self::factory()->post->create( [ 'post_author' => $author_id ] );
		$this->go_to( get_author_posts_url( $author_id ) );

		$output = $this->render_with_post( '<!-- wp:newspack-blocks/author-profile {"isContextual":true,"layoutVersion":2,"variation":"avatar-left"} /-->', $post_id );

		$this->assertStringContainsString( 'Sam Columnist', $output );
		$this->assertStringContainsString( 'Writes about city hall.', $output );
		$this->assertStringNotContainsString( 'Other Writer', $output );
	}

	/**
	 * On an author archive for someone who isn't a user, such as a guest author, the profile shows nobody.
	 */
	public function test_author_profile_shows_nobody_for_non_user_archive() {
		$author_id = self::factory()->user->create( [ 'display_name' => 'Sam Columnist' ] );
		self::factory()->post->create( [ 'post_author' => $author_id ] );
		$this->go_to( get_author_posts_url( $author_id ) );
		$GLOBALS['wp_query']->queried_object = (object) [ 'ID' => $author_id ];

		$this->assertSame( '', do_blocks( '<!-- wp:newspack-blocks/author-profile {"isContextual":true} /-->' ) );
	}

	/**
	 * The author archive has one heading, for screen readers, and shows the author's name once, in the profile.
	 */
	public function test_author_archive_has_one_heading_and_one_visible_name() {
		$author_id = self::factory()->user->create( [ 'display_name' => 'Sam Columnist' ] );
		self::factory()->post->create( [ 'post_author' => $author_id ] );
		$this->go_to( get_author_posts_url( $author_id ) );

		$template = get_block_template( get_stylesheet() . '//author' );
		$output   = do_blocks( $template->content );
		$header   = substr( $output, strpos( $output, '<main' ), strpos( $output, 'wp-block-columns' ) - strpos( $output, '<main' ) );

		$this->assertSame( 1, preg_match_all( '/<h1\b[^>]*>/', $output, $headings ) );
		$this->assertStringContainsString( 'screen-reader-text', $headings[0][0] );
		$this->assertSame( 2, substr_count( $header, 'Sam Columnist' ) );
		$this->assertMatchesRegularExpression( '/<h1\b[^>]*screen-reader-text[^>]*>Sam Columnist<\/h1>/', $header );
	}

	/**
	 * The site logo shows core's site logo when the site has one.
	 */
	public function test_site_logo_renders_core_logo() {
		$logo_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		set_theme_mod( 'custom_logo', $logo_id );

		$output = do_blocks( '<!-- wp:newspack/site-logo {"width":256,"inDarkMode":"keep","anchor":"masthead"} /-->' );

		$this->assertStringContainsString( 'wp-block-site-logo', $output );
		$this->assertStringContainsString( 'id="masthead"', $output );
		$this->assertStringContainsString( 'custom-logo', $output );
	}

	/**
	 * The site logo shows the site title, linked home, when the site has no logo, so the header isn't empty.
	 */
	public function test_site_logo_renders_site_title_without_logo() {
		update_option( 'blogname', 'The Riverside Ledger' );
		$this->go_to( home_url( '/' ) );

		$linked   = do_blocks( '<!-- wp:newspack/site-logo {"width":256} /-->' );
		$unlinked = do_blocks( '<!-- wp:newspack/site-logo {"isLink":false} /-->' );

		$this->assertStringContainsString( 'class="wp-block-newspack-site-logo"', $linked );
		$this->assertStringContainsString( '<p class="wp-block-site-title"><a href="' . esc_url( home_url( '/' ) ) . '" rel="home" aria-current="page">The Riverside Ledger</a></p>', $linked );
		$this->assertStringContainsString( '<p class="wp-block-site-title">The Riverside Ledger</p>', $unlinked );
	}

	/**
	 * The site title takes the theme's first-level heading font, or its heading font, as a CSS value.
	 */
	public function test_site_title_takes_heading_font() {
		$set_fonts = function ( $theme_json ) {
			return $theme_json->update_with(
				[
					'version' => 3,
					'styles'  => [
						'elements' => [
							'h1'      => [ 'typography' => [ 'fontFamily' => 'var:preset|font-family|display-serif' ] ],
							'heading' => [ 'typography' => [ 'fontFamily' => 'var:preset|font-family|body-sans' ] ],
						],
					],
				]
			);
		};
		add_filter( 'wp_theme_json_data_theme', $set_fonts );
		wp_clean_theme_json_cache();
		// Reset the per-request cache of the font, so it reads the filtered styles.
		( new ReflectionProperty( Block_Fallbacks::class, 'heading_font' ) )->setValue( null, null );

		$output = do_blocks( '<!-- wp:newspack/site-logo /-->' );

		remove_filter( 'wp_theme_json_data_theme', $set_fonts );
		wp_clean_theme_json_cache();
		( new ReflectionProperty( Block_Fallbacks::class, 'heading_font' ) )->setValue( null, null );

		$this->assertStringContainsString( 'style="font-family:var(--wp--preset--font-family--display-serif)"', $output );
	}

	/**
	 * The site title links home even when the URL filter returns something other than a string.
	 */
	public function test_site_title_links_home_when_url_filter_misbehaves() {
		$bad_url = function () {
			return [ 'not', 'a', 'url' ];
		};
		add_filter( 'newspack_site_title_url', $bad_url );

		$output = do_blocks( '<!-- wp:newspack/site-logo /-->' );

		remove_filter( 'newspack_site_title_url', $bad_url );

		$this->assertStringContainsString( 'href="' . esc_url( home_url( '/' ) ) . '"', $output );
	}

	/**
	 * Site chrome blocks render their core equivalents.
	 */
	public function test_site_blocks_render_core_equivalents() {
		$search    = do_blocks( '<!-- wp:newspack/overlay-search /-->' );
		$copyright = do_blocks( '<!-- wp:newspack/copyright {"showSiteTitle":true} /-->' );

		$this->assertStringContainsString( 'wp-block-search__button-only', $search );
		$this->assertStringContainsString( wp_date( 'Y' ), $copyright );
		$this->assertStringContainsString( get_bloginfo( 'name' ), $copyright );
	}

	/**
	 * Patterns always place the Newspack blocks, so a pattern inserted or a template saved
	 * without the plugin still gets the real blocks once the plugin is activated.
	 */
	public function test_patterns_place_newspack_blocks_without_their_plugin() {
		foreach ( Block_Fallbacks::get_names() as $name ) {
			unregister_block_type( $name );
		}

		$this->assertStringContainsString( 'wp:newspack/byline', $this->pattern_markup( 'post-meta/post-meta-compact.php' ) );
		$this->assertStringContainsString( 'wp:newspack/avatar', $this->pattern_markup( 'post-meta/post-meta-single-line-avatar.php' ) );
		$this->assertStringContainsString( 'wp:newspack-blocks/author-profile', $this->pattern_markup( 'author-bio/author-bio.php' ) );
		$this->assertStringContainsString( 'wp:newspack/color-scheme-switch', $this->pattern_markup( 'footer/footer-desktop-style-1.php' ) );
		$this->assertStringContainsString( 'wp:newspack/site-logo', $this->pattern_markup( 'header/header-desktop-style-1.php' ) );
	}

	/**
	 * Every stand-in block in the theme's markup uses only attributes the stand-in keeps, so
	 * an editor save without the plugin can't drop one.
	 */
	public function test_theme_markup_uses_kept_attributes() {
		$kept = [];
		foreach ( Block_Fallbacks::get_names() as $name ) {
			$block_type    = WP_Block_Type_Registry::get_instance()->get_registered( $name );
			$kept[ $name ] = array_merge( array_keys( (array) $block_type->attributes ), [ 'lock', 'metadata' ] );
		}

		$root  = dirname( __DIR__ );
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
		$found = 0;
		foreach ( $files as $file ) {
			$path = $file->getPathname();
			if ( ! preg_match( '#^/(parts|templates|patterns)/.+\.(html|php)$#', substr( $path, strlen( $root ) ) ) ) {
				continue;
			}
			$markup = 'php' === $file->getExtension() ? $this->pattern_markup( substr( $path, strlen( $root . '/patterns/' ) ) ) : file_get_contents( $path ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
			$found += $this->assert_kept_attributes( parse_blocks( $markup ), $kept, $path );
		}

		$this->assertGreaterThan( 0, $found );
	}

	/**
	 * Check the stand-in blocks in a list of blocks, at any depth.
	 *
	 * @param array   $blocks Parsed blocks.
	 * @param array[] $kept   Attribute names each stand-in keeps, keyed by block name.
	 * @param string  $path   File the blocks came from.
	 * @return int Number of stand-in blocks checked.
	 */
	private function assert_kept_attributes( $blocks, $kept, $path ) {
		$found = 0;
		foreach ( $blocks as $block ) {
			if ( isset( $kept[ $block['blockName'] ] ) ) {
				++$found;
				$this->assertSame( [], array_diff( array_keys( $block['attrs'] ), $kept[ $block['blockName'] ] ), $path . ': ' . $block['blockName'] );
			}
			$found += $this->assert_kept_attributes( $block['innerBlocks'], $kept, $path );
		}
		return $found;
	}
}
