<?php
/**
 * Tests for the My Account links menu.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\My_Account_Links;
use Newspack\Reader_Activation;

/**
 * The links from a chosen site menu show above Sign out in My Account, and
 * nothing shows when no menu is chosen.
 */
class Newspack_Test_My_Account_Links extends WP_UnitTestCase {
	/**
	 * Turn Audience Management on, with a native account page.
	 */
	public function set_up() {
		parent::set_up();
		add_filter( 'newspack_reader_activation_enabled', '__return_true' );
		update_option( My_Account::PAGE_ID_OPTION, self::factory()->post->create( [ 'post_type' => 'page' ] ) );
		My_Account_Links::flush_cache();
		$this->go_to( home_url( '/' ) );
	}

	/**
	 * Restore state.
	 */
	public function tear_down() {
		remove_filter( 'newspack_reader_activation_enabled', '__return_true' );
		delete_option( My_Account::PAGE_ID_OPTION );
		delete_option( My_Account_Links::get_option_name() );
		switch_theme( WP_DEFAULT_THEME );
		My_Account_Links::flush_cache();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * A classic menu with a nested item.
	 *
	 * @return int Menu term ID.
	 */
	private function create_nav_menu(): int {
		$menu_id = wp_create_nav_menu( 'Reader Help ' . wp_generate_password( 6, false ) );
		$parent  = wp_update_nav_menu_item( $menu_id, 0, $this->menu_item( 'Help', '#' ) );
		$faq     = wp_update_nav_menu_item( $menu_id, 0, $this->menu_item( 'FAQ', 'https://example.test/faq/', $parent ) );
		wp_update_nav_menu_item( $menu_id, 0, $this->menu_item( 'Contact &amp; <em>support</em>', 'https://example.test/contact/', $faq ) );
		wp_update_nav_menu_item( $menu_id, 0, $this->menu_item( 'Privacy Policy', 'https://example.test/privacy/' ) );
		return $menu_id;
	}

	/**
	 * Data for a custom menu link.
	 *
	 * @param string $title  Title.
	 * @param string $url    URL.
	 * @param int    $parent Parent item ID.
	 */
	private function menu_item( string $title, string $url, int $parent = 0 ): array {
		return [
			'menu-item-title'     => $title,
			'menu-item-url'       => $url,
			'menu-item-status'    => 'publish',
			'menu-item-type'      => 'custom',
			'menu-item-parent-id' => $parent,
		];
	}

	/**
	 * A published block theme navigation.
	 *
	 * @param string $content Block markup.
	 * @param string $status  Post status.
	 * @return int Post ID.
	 */
	private function create_navigation( string $content, string $status = 'publish' ): int {
		return self::factory()->post->create(
			[
				'post_type'    => 'wp_navigation',
				'post_status'  => $status,
				'post_title'   => 'Footer',
				'post_content' => $content,
			]
		);
	}

	/**
	 * Choose a menu through the setting.
	 *
	 * @param string $value Reference.
	 */
	private function choose( string $value ): void {
		Reader_Activation::update_setting( My_Account_Links::SETTING, $value );
	}

	/**
	 * Sign in a reader.
	 *
	 * @param array $data User data.
	 */
	private function sign_in_reader( array $data = [] ): void {
		$user_id = self::factory()->user->create(
			array_merge(
				[
					'role'         => 'subscriber',
					'user_email'   => 'reader@example.test',
					'display_name' => 'reader',
				],
				$data
			)
		);
		update_user_meta( $user_id, 'np_reader', true );
		wp_set_current_user( $user_id );
	}

	/**
	 * Render the My Account sidebar.
	 */
	private function render_sidebar(): string {
		$method = new ReflectionMethod( My_Account::class, 'render_navigation' );
		$method->setAccessible( true );
		ob_start();
		$method->invoke( null );
		return (string) ob_get_clean();
	}

	/**
	 * With no menu chosen there are no links, and nothing changes in the footer.
	 */
	public function test_no_menu_adds_no_links() {
		$this->assertSame( '', Reader_Activation::get_setting( My_Account_Links::SETTING ) );
		$this->assertSame( [], My_Account_Links::get_items() );
		$this->assertSame( [], apply_filters( 'newspack_my_account_navigation_footer_items', [] ) );

		$this->sign_in_reader();
		$this->assertStringNotContainsString( 'Site links', $this->render_sidebar() );
	}

	/**
	 * A classic menu's links come out flat and in menu order, with plain-text
	 * labels. A placeholder parent that links nowhere is left out.
	 */
	public function test_classic_menu_links_are_flat_and_in_order() {
		$menu_id = $this->create_nav_menu();
		$this->choose( 'nav_menu:' . $menu_id );

		$this->assertSame( 'nav_menu:' . $menu_id, Reader_Activation::get_setting( My_Account_Links::SETTING ) );
		$this->assertSame(
			[
				[
					'label' => 'FAQ',
					'url'   => 'https://example.test/faq/',
				],
				[
					'label' => 'Contact & support',
					'url'   => 'https://example.test/contact/',
				],
				[
					'label' => 'Privacy Policy',
					'url'   => 'https://example.test/privacy/',
				],
			],
			My_Account_Links::get_items()
		);
	}

	/**
	 * A block theme navigation contributes its link and submenu blocks, nested ones
	 * included, with each post or term link at its current address. What the
	 * navigation block would hide stays out: other blocks, links to unpublished
	 * posts, and a submenu without a label or to an unpublished post, along with
	 * everything in it.
	 */
	public function test_block_navigation_keeps_what_the_navigation_block_shows() {
		$draft = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		$page  = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'terms-now',
			]
		);
		$term  = self::factory()->category->create( [ 'slug' => 'opinion-now' ] );
		$id    = $this->create_navigation(
			'<!-- wp:navigation-link {"label":"FAQ","url":"https://example.test/faq/","kind":"custom"} /-->' .
			'<!-- wp:navigation-submenu {"label":"Help","url":"https://example.test/help/","kind":"custom"} -->' .
			'<!-- wp:navigation-link {"label":"Terms","url":"https://example.test/terms-before/","kind":"post-type","type":"page","id":' . $page . '} /-->' .
			'<!-- wp:navigation-link {"label":"Opinion","url":"https://example.test/opinion-before/","kind":"taxonomy","type":"category","id":' . $term . '} /-->' .
			'<!-- wp:navigation-link {"label":"Draft","url":"https://example.test/draft/","type":"post","id":' . $draft . '} /-->' .
			'<!-- /wp:navigation-submenu -->' .
			'<!-- wp:navigation-submenu {"label":"Hidden","url":"https://example.test/hidden/","kind":"post-type","type":"post","id":' . $draft . '} -->' .
			'<!-- wp:navigation-link {"label":"Under a draft","url":"https://example.test/under-draft/","kind":"custom"} /-->' .
			'<!-- /wp:navigation-submenu -->' .
			'<!-- wp:navigation-submenu {"url":"https://example.test/unlabelled/","kind":"custom"} -->' .
			'<!-- wp:navigation-link {"label":"Under no label","url":"https://example.test/under-no-label/","kind":"custom"} /-->' .
			'<!-- /wp:navigation-submenu -->' .
			'<!-- wp:page-list /-->' .
			'<!-- wp:search {"label":"Search"} /-->'
		);
		$this->choose( 'wp_navigation:' . $id );

		$items = My_Account_Links::get_items();
		$this->assertSame( [ 'FAQ', 'Help', 'Terms', 'Opinion' ], array_column( $items, 'label' ) );
		$this->assertSame( get_permalink( $page ), $items[2]['url'] );
		$this->assertSame( get_term_link( $term ), $items[3]['url'] );
	}

	/**
	 * Without the navigation block's shared helper, a link to a post or page by ID
	 * still renders only for an existing post with an allowed status, and the
	 * navigation block's status filter still applies.
	 */
	public function test_post_status_fallback_matches_the_navigation_block() {
		$check = new ReflectionMethod( My_Account_Links::class, 'link_block_post_is_allowed' );
		$check->setAccessible( true );
		$draft     = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		$published = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$link      = function ( array $attrs ) use ( $check ) {
			$block = [
				'blockName'    => 'core/navigation-link',
				'attrs'        => $attrs,
				'innerBlocks'  => [],
				'innerHTML'    => '',
				'innerContent' => [],
			];
			return $check->invoke( null, $attrs, $block );
		};

		$this->assertTrue(
			$link(
				[
					'kind' => 'custom',
					'url'  => 'https://example.test/',
				] 
			) 
		);
		$this->assertTrue(
			$link(
				[
					'kind' => 'post-type',
					'id'   => $published,
				] 
			) 
		);
		$this->assertFalse(
			$link(
				[
					'kind' => 'post-type',
					'id'   => $draft,
				] 
			) 
		);
		$this->assertFalse(
			$link(
				[
					'type' => 'page',
					'id'   => 999999,
				] 
			) 
		);

		$allow_drafts = function () {
			return [ 'publish', 'draft' ];
		};
		add_filter( 'render_block_core_navigation_link_allowed_post_status', $allow_drafts );
		$this->assertTrue(
			$link(
				[
					'type' => 'post',
					'id'   => $draft,
				] 
			) 
		);
		remove_filter( 'render_block_core_navigation_link_allowed_post_status', $allow_drafts );
	}

	/**
	 * Only a reference to an existing classic menu or a published block theme
	 * navigation is stored.
	 */
	public function test_setting_rejects_invalid_references() {
		$menu_id = $this->create_nav_menu();
		$post_id = self::factory()->post->create();
		$draft   = $this->create_navigation( '', 'draft' );

		foreach ( [ 'nav_menu:999999', 'wp_navigation:' . $post_id, 'wp_navigation:' . $draft, 'nav_menu:0', 'nav_menu:' . $menu_id . 'x', 'post:' . $post_id, [ 'nav_menu', $menu_id ], 'nonsense' ] as $value ) {
			$this->choose( 'nav_menu:' . $menu_id );
			Reader_Activation::update_setting( My_Account_Links::SETTING, $value );
			$this->assertSame( '', Reader_Activation::get_setting( My_Account_Links::SETTING ), wp_json_encode( $value ) );
		}
		$this->assertSame( [], My_Account_Links::get_items() );
	}

	/**
	 * A menu deleted after it was chosen shows nothing.
	 */
	public function test_deleted_menu_shows_nothing() {
		$menu_id = $this->create_nav_menu();
		$this->choose( 'nav_menu:' . $menu_id );
		$this->assertNotEmpty( My_Account_Links::get_items() );

		wp_delete_nav_menu( $menu_id );
		$this->assertSame( [], My_Account_Links::get_items() );
	}

	/**
	 * A block theme navigation deleted after it was chosen shows nothing, drops out
	 * of the setting, and leaves the footer without links.
	 */
	public function test_deleted_navigation_shows_nothing() {
		$post_id = $this->create_navigation( '<!-- wp:navigation-link {"label":"FAQ","url":"https://example.test/faq/","kind":"custom"} /-->' );
		$this->choose( 'wp_navigation:' . $post_id );
		$this->assertNotEmpty( My_Account_Links::get_items() );

		wp_delete_post( $post_id, true );

		$this->assertSame( [], My_Account_Links::get_items() );
		$this->assertSame( '', My_Account_Links::get_current_ref() );
		$this->assertSame( [], My_Account_Links::get_footer_items() );

		$this->sign_in_reader();
		$html = $this->render_sidebar();
		$this->assertStringNotContainsString( 'Site links', $html );
		$this->assertStringContainsString( 'action=logout', $html );
	}

	/**
	 * Count how often the chosen classic menu's items are read.
	 *
	 * @return object Counter with a `count` property.
	 */
	private function count_menu_reads(): object {
		$reads = (object) [ 'count' => 0 ];
		add_filter(
			'wp_get_nav_menu_items',
			function ( $items ) use ( $reads ) {
				++$reads->count;
				return $items;
			}
		);
		return $reads;
	}

	/**
	 * A classic menu link keeps its own label when WooCommerce is set to rewrite the
	 * next title on an account page, and the page still gets its rewritten title.
	 */
	public function test_classic_menu_labels_skip_the_account_endpoint_title() {
		if ( ! function_exists( 'wc_page_endpoint_title' ) ) {
			/**
			 * Stand-in for WooCommerce's one-shot account endpoint title filter.
			 *
			 * @param string $title Title.
			 * @return string
			 */
			function wc_page_endpoint_title( $title ) {
				remove_filter( 'the_title', 'wc_page_endpoint_title' );
				return 'Subscription #485';
			}
		}
		$menu_id = wp_create_nav_menu( 'Reader Help ' . wp_generate_password( 6, false ) );
		$help_id = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Help',
			]
		);
		wp_update_nav_menu_item(
			$menu_id,
			0,
			[
				'menu-item-title'     => '',
				'menu-item-object'    => 'page',
				'menu-item-object-id' => $help_id,
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
			]
		);
		wp_update_nav_menu_item( $menu_id, 0, $this->menu_item( 'Contact', 'https://example.test/contact/' ) );
		$this->choose( 'nav_menu:' . $menu_id );
		add_filter( 'the_title', 'wc_page_endpoint_title', 10, 2 );

		$labels = array_column( My_Account_Links::get_items(), 'label' );

		$this->assertSame( [ 'Help', 'Contact' ], $labels );
		$this->assertSame( 'Subscription #485', apply_filters( 'the_title', 'Account', 0 ) );
		remove_filter( 'the_title', 'wc_page_endpoint_title' );
	}

	/**
	 * A classic menu is read for each request, so a plugin that filters its items
	 * per reader (by role, say) shows each reader their own links.
	 */
	public function test_classic_menu_is_read_for_each_reader() {
		$this->choose( 'nav_menu:' . $this->create_nav_menu() );
		$reads   = $this->count_menu_reads();
		$by_role = function ( $items ) {
			return current_user_can( 'edit_posts' ) ? $items : array_slice( $items, 0, 2 );
		};
		add_filter( 'wp_get_nav_menu_items', $by_role );

		$this->sign_in_reader();
		$reader_links = array_column( My_Account_Links::get_items(), 'label' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$editor_links = array_column( My_Account_Links::get_items(), 'label' );
		remove_filter( 'wp_get_nav_menu_items', $by_role );

		$this->assertSame( [ 'FAQ' ], $reader_links );
		$this->assertCount( 3, $editor_links );
		$this->assertSame( 2, $reads->count );
		$this->assertFalse( wp_cache_get( My_Account_Links::CACHE_KEY, My_Account_Links::CACHE_GROUP ) );
	}

	/**
	 * A block theme navigation is the same for every reader, so its links are built
	 * once and served from the cache.
	 */
	public function test_block_navigation_links_are_cached() {
		$id = $this->create_navigation( '<!-- wp:navigation-link {"label":"FAQ","url":"https://example.test/faq/","kind":"custom"} /-->' );
		$this->choose( 'wp_navigation:' . $id );
		My_Account_Links::get_items();

		$cached          = wp_cache_get( My_Account_Links::CACHE_KEY, My_Account_Links::CACHE_GROUP );
		$cached['items'] = [
			[
				'label' => 'From the cache',
				'url'   => 'https://example.test/cached/',
			],
		];
		wp_cache_set( My_Account_Links::CACHE_KEY, $cached, My_Account_Links::CACHE_GROUP );
		$this->sign_in_reader();
		$this->assertSame( [ 'From the cache' ], array_column( My_Account_Links::get_items(), 'label' ) );
	}

	/**
	 * Saving or deleting a navigation, publishing, renaming or deleting a post each
	 * clear the cached links.
	 */
	public function test_navigation_and_post_changes_clear_the_cache() {
		$this->choose( 'wp_navigation:' . $this->create_navigation( '<!-- wp:navigation-link {"label":"FAQ","url":"https://example.test/faq/","kind":"custom"} /-->' ) );
		$cached = function () {
			return false !== wp_cache_get( My_Account_Links::CACHE_KEY, My_Account_Links::CACHE_GROUP );
		};

		$changes = [
			'navigation save'   => function () {
				$this->create_navigation( '', 'draft' );
			},
			'navigation delete' => function () {
				wp_delete_post( $this->create_navigation( '', 'draft' ), true );
			},
			'post published'    => function () {
				self::factory()->post->create( [ 'post_status' => 'publish' ] );
			},
			'published renamed' => function () {
				$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
				My_Account_Links::get_items();
				wp_update_post(
					[
						'ID'         => $post_id,
						'post_title' => 'Renamed',
					]
				);
			},
			'published deleted' => function () {
				$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
				My_Account_Links::get_items();
				wp_delete_post( $post_id, true );
			},
		];
		foreach ( $changes as $change => $apply ) {
			My_Account_Links::get_items();
			$this->assertTrue( $cached(), $change );
			$apply();
			$this->assertFalse( $cached(), $change );
		}

		My_Account_Links::get_items();
		self::factory()->post->create( [ 'post_status' => 'draft' ] );
		$this->assertTrue( $cached(), 'a draft saved' );
	}

	/**
	 * A Customizer preview sees unsaved changes, so it never fills the cache readers
	 * are served from.
	 */
	public function test_customizer_preview_never_fills_the_cache() {
		$this->choose( 'wp_navigation:' . $this->create_navigation( '<!-- wp:navigation-link {"label":"FAQ","url":"https://example.test/faq/","kind":"custom"} /-->' ) );
		require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';
		global $wp_customize;
		$wp_customize = new WP_Customize_Manager(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$previewing   = new ReflectionProperty( WP_Customize_Manager::class, 'previewing' );
		$previewing->setAccessible( true );
		$previewing->setValue( $wp_customize, true );
		$this->assertTrue( is_customize_preview() );

		My_Account_Links::get_items();
		$wp_customize = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertFalse( wp_cache_get( My_Account_Links::CACHE_KEY, My_Account_Links::CACHE_GROUP ) );
	}

	/**
	 * A classic theme lists classic menus, and a choice of another type stays listed.
	 */
	public function test_choices_list_classic_menus_and_keep_the_current_choice() {
		$menu_id = wp_create_nav_menu( 'Help & Support' );
		$this->assertContains(
			[
				'value' => 'nav_menu:' . $menu_id,
				'label' => 'Help & Support',
			],
			My_Account_Links::get_choices()
		);

		$navigation_id = $this->create_navigation( '<!-- wp:navigation-link {"label":"FAQ","url":"https://example.test/faq/"} /-->' );
		$this->choose( 'wp_navigation:' . $navigation_id );
		$choices = My_Account_Links::get_choices();
		$this->assertContains( 'wp_navigation:' . $navigation_id, array_column( $choices, 'value' ) );
		$this->assertContains( 'Footer', array_column( $choices, 'label' ) );
	}

	/**
	 * The sidebar shows the reader, here by an email address that
	 * their generic display name stands for, with their avatar beside it only on a
	 * block theme that shows avatars. The avatar is decorative, and the email is escaped.
	 */
	public function test_account_block_shows_the_avatar_only_when_the_site_shows_avatars() {
		$user_id = self::factory()->user->create(
			[
				'role'         => 'subscriber',
				'user_email'   => "o'reilly+news@example.test",
				'display_name' => "o'reilly+news",
			]
		);
		update_user_meta( $user_id, 'np_reader', true );
		wp_set_current_user( $user_id );

		update_option( 'show_avatars', 1 );
		$html = $this->render_sidebar();
		$this->assertStringNotContainsString( 'newspack-my-account__avatar', $html, 'classic theme' );

		switch_theme( 'twentytwentyfour' );
		if ( ! wp_is_block_theme() ) {
			$this->markTestSkipped( 'No block theme available.' );
		}
		$html = $this->render_sidebar();
		$this->assertMatchesRegularExpression( "/<img alt=''[^>]*class='[^']*newspack-my-account__avatar/", $html );
		$this->assertStringContainsString( '<span class="screen-reader-text">Signed in as</span>', $html );
		$this->assertStringContainsString( 'title="o&#039;reilly+news@example.test">o&#039;reilly+news@example.test</span>', $html );

		update_option( 'show_avatars', 0 );
		$html = $this->render_sidebar();
		$this->assertStringNotContainsString( 'newspack-my-account__avatar', $html );
		$this->assertStringContainsString( 'newspack-my-account__signed-in-email', $html );
		delete_option( 'show_avatars' );
	}

	/**
	 * The sidebar shows the links above Sign out, in a navigation landmark of its
	 * own, and says who is signed in.
	 */
	public function test_sidebar_shows_the_links_above_sign_out() {
		$this->choose( 'nav_menu:' . $this->create_nav_menu() );
		$this->sign_in_reader();
		$email = wp_get_current_user()->user_email;

		$html = $this->render_sidebar();
		$this->assertMatchesRegularExpression( '/Signed in as<\/span>\s*<span class="newspack-my-account__signed-in-email" dir="ltr" title="' . preg_quote( esc_attr( $email ), '/' ) . '">' . preg_quote( esc_html( $email ), '/' ) . '<\/span>/', $html );
		$this->assertMatchesRegularExpression( '/<nav[^>]+aria-label="Site links"/', $html );
		$this->assertStringContainsString( 'href="https://example.test/faq/"', $html );
		$this->assertStringContainsString( '>Contact &amp; support<', $html );
		$this->assertStringContainsString( 'href="https://example.test/privacy/"', $html );
		$this->assertLessThan( strrpos( $html, 'action=logout' ), strpos( $html, 'href="https://example.test/privacy/"' ) );
	}

	/**
	 * The sidebar footer adds one links landmark and no other, so it nests no
	 * landmark inside another and repeats no label.
	 */
	public function test_footer_landmarks_are_siblings_without_duplicates() {
		$this->choose( 'nav_menu:' . $this->create_nav_menu() );
		$this->sign_in_reader();
		update_user_meta( get_current_user_id(), Reader_Activation::EMAIL_VERIFIED, true );

		$sidebar = $this->render_sidebar();

		$this->assertSame( 1, preg_match_all( '/<nav[^>]+aria-label="Site links"/', $sidebar ) );
		$this->assertDoesNotMatchRegularExpression( '/<nav\b(?:(?!<\/nav>).)*<nav\b/s', $sidebar );

		preg_match_all( '/<nav\b[^>]*aria-label="([^"]+)"/', $sidebar, $labels );
		$this->assertSame( [ 'Account pages', 'Site links' ], $labels[1] );
	}

	/**
	 * The sidebar's exit link has a chevron, and its label sits in its own span so the story swap keeps the chevron.
	 */
	public function test_sidebar_exit_link_has_a_chevron_and_a_label_span() {
		$this->sign_in_reader();
		$html = $this->render_sidebar();

		$this->assertSame( 1, preg_match( '#<a\b[^>]*class="newspack-my-account__home-link newspack-ui__link"[^>]*>(.*?)</a>#s', $html, $link ) );
		$this->assertStringStartsWith( get_echo( [ Newspack\Newspack_UI_Icons::class, 'print_svg' ], [ 'chevronLeft' ] ), $link[1] );
		$this->assertMatchesRegularExpression( '#<span class="newspack-my-account__home-link-label">[^<]+</span>$#', $link[1] );
	}

	/**
	 * An unverified reader's sidebar keeps the homepage link and Sign out but lists no account pages, and a verified reader's lists them.
	 */
	public function test_sidebar_lists_no_account_pages_for_an_unverified_reader() {
		$this->sign_in_reader();
		$user_id = get_current_user_id();

		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, false );
		$html = $this->render_sidebar();
		$this->assertStringNotContainsString( 'newspack-my-account__navigation-list', $html );
		$this->assertStringNotContainsString( 'newspack-my-account__navigation-tabs', $html );
		$this->assertStringContainsString( 'newspack-my-account__home-link', $html );
		$this->assertStringContainsString( 'newspack-my-account__sign-out-link', $html );
		$this->assertStringContainsString( 'newspack-my-account__navigation--verify', $html );

		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, true );
		$html = $this->render_sidebar();
		$this->assertStringContainsString( 'newspack-my-account__navigation-list', $html );
		$this->assertStringContainsString( 'newspack-my-account__navigation-tabs', $html );
		$this->assertStringNotContainsString( 'newspack-my-account__navigation--verify', $html );
	}

	/**
	 * A reader with a real display name is shown in the sidebar by that name alone,
	 * not by email address, and the name takes the page direction.
	 */
	public function test_sidebar_shows_a_real_display_name_instead_of_the_email() {
		$this->sign_in_reader( [ 'display_name' => 'Avery Reader' ] );
		$html = $this->render_sidebar();
		$this->assertStringContainsString( '<span class="newspack-my-account__signed-in-email" title="Avery Reader">Avery Reader</span>', $html );
		$this->assertStringContainsString( 'Signed in as', $html );
		$this->assertStringNotContainsString( 'reader@example.test', $html );
	}

	/**
	 * A generic display name the reader saved on purpose shows in the sidebar as their name.
	 */
	public function test_sidebar_shows_a_deliberately_saved_generic_name() {
		$this->sign_in_reader(
			[
				'user_email'   => 'jane.doe@example.test',
				'display_name' => 'jane-doe',
			]
		);
		update_user_meta( get_current_user_id(), Reader_Activation::READER_SAVED_GENERIC_DISPLAY_NAME, 1 );
		$html = $this->render_sidebar();
		$this->assertStringContainsString( '<span class="newspack-my-account__signed-in-email" title="jane-doe">jane-doe</span>', $html );
		$this->assertStringNotContainsString( 'jane.doe@example.test', $html );
	}

	/**
	 * An empty name or email counts as a placeholder, and a name the reader saved
	 * on purpose does not, even when it matches the email.
	 */
	public function test_email_derived_display_name_helper() {
		$this->sign_in_reader(
			[
				'user_email'   => 'jane.doe@example.test',
				'display_name' => 'jane-doe',
			]
		);
		$reader = wp_get_current_user();
		$this->assertTrue( Reader_Activation::has_email_derived_display_name( $reader ) );

		update_user_meta( $reader->ID, Reader_Activation::READER_SAVED_GENERIC_DISPLAY_NAME, 1 );
		$this->assertFalse( Reader_Activation::has_email_derived_display_name( $reader ) );

		delete_user_meta( $reader->ID, Reader_Activation::READER_SAVED_GENERIC_DISPLAY_NAME );
		$reader->display_name = 'Jane Doe';
		$this->assertFalse( Reader_Activation::has_email_derived_display_name( $reader ) );
		$reader->display_name = '';
		$this->assertTrue( Reader_Activation::has_email_derived_display_name( $reader ) );
		$reader->display_name = 'Jane Doe';
		$reader->user_email   = '';
		$this->assertTrue( Reader_Activation::has_email_derived_display_name( $reader ) );
	}
}
