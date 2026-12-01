<?php
/**
 * Tests for the My Account links menu.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account;
use Newspack\My_Account_Drawer;
use Newspack\My_Account_Links;
use Newspack\Reader_Activation;

/**
 * The links from a chosen site menu show above Sign out in My Account and the
 * My Account drawer, and nothing shows when no menu is chosen.
 */
class Newspack_Test_My_Account_Links extends WP_UnitTestCase {
	/**
	 * Turn Audience Management on, with a native account page.
	 */
	public function set_up() {
		parent::set_up();
		add_filter( 'newspack_reader_activation_enabled', '__return_true' );
		update_option( My_Account::PAGE_ID_OPTION, self::factory()->post->create( [ 'post_type' => 'page' ] ) );
		My_Account_Links::bust();
		$this->go_to( home_url( '/' ) );
	}

	/**
	 * Restore state.
	 */
	public function tear_down() {
		remove_filter( 'newspack_reader_activation_enabled', '__return_true' );
		delete_option( My_Account::PAGE_ID_OPTION );
		delete_option( My_Account_Links::get_option_name() );
		My_Account_Links::bust();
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
		$faq     = wp_update_nav_menu_item( $menu_id, 0, $this->menu_item( 'FAQ', 'https://example.test/faq/' ) );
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
	 */
	private function sign_in_reader(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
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
	 * Render the My Account drawer.
	 */
	private function render_drawer(): string {
		ob_start();
		My_Account_Drawer::render();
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
		$this->assertStringNotContainsString( 'Site links', $this->render_drawer() );
	}

	/**
	 * A classic menu's links come out flat and in menu order, with plain-text labels.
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
	 * included. Other blocks, and links to unpublished posts, are left out.
	 */
	public function test_block_navigation_keeps_only_published_link_blocks() {
		$draft = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		$page  = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
			]
		);
		$id    = $this->create_navigation(
			'<!-- wp:navigation-link {"label":"FAQ","url":"https://example.test/faq/","kind":"custom"} /-->' .
			'<!-- wp:navigation-submenu {"label":"Help","url":"https://example.test/help/","kind":"custom"} -->' .
			'<!-- wp:navigation-link {"label":"Terms","url":"https://example.test/terms/","kind":"post-type","type":"page","id":' . $page . '} /-->' .
			'<!-- wp:navigation-link {"label":"Draft","url":"https://example.test/draft/","kind":"post-type","type":"post","id":' . $draft . '} /-->' .
			'<!-- /wp:navigation-submenu -->' .
			'<!-- wp:page-list /-->' .
			'<!-- wp:search {"label":"Search"} /-->'
		);
		$this->choose( 'wp_navigation:' . $id );

		$this->assertSame( [ 'FAQ', 'Help', 'Terms' ], array_column( My_Account_Links::get_items(), 'label' ) );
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
	 * The links are cached for every reader, and editing the menu clears them.
	 */
	public function test_links_are_cached_until_the_menu_changes() {
		$menu_id = $this->create_nav_menu();
		$this->choose( 'nav_menu:' . $menu_id );
		My_Account_Links::get_items();

		global $wpdb;
		$before = $wpdb->num_queries;
		My_Account_Links::get_items();
		$this->assertSame( $before, $wpdb->num_queries );

		wp_update_nav_menu_item( $menu_id, 0, $this->menu_item( 'Terms of Service', 'https://example.test/terms/' ) );
		$this->assertContains( 'Terms of Service', array_column( My_Account_Links::get_items(), 'label' ) );
	}

	/**
	 * A classic theme lists classic menus, and a choice of another type stays listed.
	 */
	public function test_choices_list_classic_menus_and_keep_the_current_choice() {
		$menu_id = $this->create_nav_menu();
		$this->assertContains( 'nav_menu:' . $menu_id, array_column( My_Account_Links::get_choices(), 'value' ) );

		$navigation_id = $this->create_navigation( '<!-- wp:navigation-link {"label":"FAQ","url":"https://example.test/faq/"} /-->' );
		$this->choose( 'wp_navigation:' . $navigation_id );
		$choices = My_Account_Links::get_choices();
		$this->assertContains( 'wp_navigation:' . $navigation_id, array_column( $choices, 'value' ) );
		$this->assertContains( 'Footer', array_column( $choices, 'label' ) );
	}

	/**
	 * The sidebar and the drawer show the links above Sign out, in a navigation
	 * landmark of their own.
	 */
	public function test_sidebar_and_drawer_show_the_links_above_sign_out() {
		$this->choose( 'nav_menu:' . $this->create_nav_menu() );
		$this->sign_in_reader();

		foreach ( [ $this->render_sidebar(), $this->render_drawer() ] as $html ) {
			$this->assertMatchesRegularExpression( '/<nav[^>]+aria-label="Site links"/', $html );
			$this->assertStringContainsString( 'href="https://example.test/faq/"', $html );
			$this->assertStringContainsString( '>Contact &amp; support<', $html );
			$this->assertLessThan( strrpos( $html, 'action=logout' ), strpos( $html, 'href="https://example.test/privacy/"' ) );
		}
	}
}
