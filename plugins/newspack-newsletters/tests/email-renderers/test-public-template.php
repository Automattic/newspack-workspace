<?php
/**
 * Class Public Template Test
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Email_Renderers\Editor_Bootstrap;

/**
 * The public newsletter template setting: theme template or the package's canvas.
 */
class Test_Public_Template extends WP_UnitTestCase {
	const THEME_TEMPLATE = '/theme/single.php';

	/**
	 * Turn the WC renderer on.
	 */
	public function set_up() {
		parent::set_up();
		Editor_Bootstrap::init();
		add_filter( 'newspack_newsletters_use_woo_renderer', '__return_true' );
	}

	/**
	 * Drop the request argument a test may have set.
	 */
	public function tear_down() {
		unset( $_GET['post'] );
		parent::tear_down();
	}

	/**
	 * Every viewer gets the theme template by default, whatever the post status.
	 *
	 * @dataProvider theme_cases
	 *
	 * @param string      $status Post status.
	 * @param string|null $role   Viewer's role, or null for a logged-out reader.
	 * @param string|null $option Stored option value, or null for none.
	 */
	public function test_theme_template_is_used( $status, $role, $option ) {
		$this->log_in_as( $role );
		if ( null !== $option ) {
			update_option( Editor_Bootstrap::PUBLIC_TEMPLATE_OPTION, $option );
		}
		$this->go_to_post( $this->create_newsletter( $status ) );

		$this->assertSame( self::THEME_TEMPLATE, $this->resolve_template() );
	}

	/**
	 * Cases that resolve to the theme template.
	 *
	 * @return array
	 */
	public function theme_cases() {
		return [
			'published, logged out, no option' => [ 'publish', null, null ],
			'published, logged out, theme'     => [ 'publish', null, 'theme' ],
			'published, logged out, unknown'   => [ 'publish', null, 'nonsense' ],
			'published, admin'                 => [ 'publish', 'administrator', null ],
			'draft, admin'                     => [ 'draft', 'administrator', null ],
			'email only, admin'                => [ 'private', 'administrator', null ],
		];
	}

	/**
	 * An email template assigned to a newsletter doesn't replace the theme's
	 * template, while one that belongs to the theme still applies.
	 *
	 * @dataProvider assigned_templates
	 *
	 * @param string $slug    Assigned template.
	 * @param bool   $applies Whether the web page may use it.
	 */
	public function test_assigned_template( $slug, $applies ) {
		$post_id = $this->create_newsletter( 'publish' );
		update_post_meta( $post_id, '_wp_page_template', $slug );
		$this->go_to_post( $post_id );
		$this->resolve_template();

		$candidates = [];
		add_filter(
			'single_template_hierarchy',
			function ( $templates ) use ( &$candidates ) {
				$candidates = $templates;
				return $templates;
			},
			PHP_INT_MAX
		);
		get_single_template();

		$this->assertSame( $applies, in_array( $slug, $candidates, true ) );
		$this->assertContains( 'single.php', $candidates );
	}

	/**
	 * Templates an editor can assign to a newsletter.
	 *
	 * @return array
	 */
	public function assigned_templates() {
		return [
			'newsletter email template' => [ Editor_Bootstrap::TEMPLATE_SLUG, false ],
			'general email template'    => [ 'email-general', false ],
			'theme template'            => [ 'single/newsletter--no-featured-image', true ],
		];
	}

	/**
	 * The minimal choice keeps the package's canvas.
	 */
	public function test_minimal_keeps_the_canvas() {
		update_option( Editor_Bootstrap::PUBLIC_TEMPLATE_OPTION, 'minimal' );
		$this->go_to_post( $this->create_newsletter( 'publish' ) );

		$this->assertStringContainsString( Editor_Bootstrap::CANVAS_TEMPLATE, $this->resolve_template() );
	}

	/**
	 * A newsletter waiting for its password never reaches the canvas, which doesn't
	 * check it. Once the reader enters the password, the site's choice applies again.
	 */
	public function test_minimal_asks_for_the_password() {
		update_option( Editor_Bootstrap::PUBLIC_TEMPLATE_OPTION, 'minimal' );
		$post_id = $this->create_newsletter( 'publish' );
		wp_update_post(
			[
				'ID'            => $post_id,
				'post_password' => 'secret',
			]
		);
		$this->go_to_post( $post_id );

		add_filter( 'post_password_required', '__return_false' );
		$this->assertStringContainsString( Editor_Bootstrap::CANVAS_TEMPLATE, $this->resolve_template() );

		remove_filter( 'post_password_required', '__return_false' );
		$this->assertSame( self::THEME_TEMPLATE, $this->resolve_template() );
	}

	/**
	 * A newsletter named in another post's `?post=` can't take that page over.
	 */
	public function test_post_argument_does_not_replace_another_page() {
		$newsletter_id = $this->create_newsletter( 'publish' );
		$this->go_to_post( self::factory()->post->create() );
		$_GET['post'] = (string) $newsletter_id;

		$this->assertSame( self::THEME_TEMPLATE, $this->resolve_template() );
	}

	/**
	 * Another plugin's email post type keeps the package's canvas.
	 */
	public function test_other_email_post_types_keep_the_canvas() {
		register_post_type( 'other_email', [ 'public' => true ] );
		add_filter(
			'woocommerce_email_editor_post_types',
			function ( $post_types ) {
				$post_types[] = [
					'name' => 'other_email',
					'args' => [],
				];
				return $post_types;
			}
		);
		$this->go_to_post( self::factory()->post->create( [ 'post_type' => 'other_email' ] ) );
		$resolved = $this->resolve_template();
		unregister_post_type( 'other_email' );

		$this->assertStringContainsString( Editor_Bootstrap::CANVAS_TEMPLATE, $resolved );
	}

	/**
	 * A preview of unsaved changes carries a nonce core accepts.
	 */
	public function test_preview_link_keeps_its_nonce() {
		$post_id = $this->create_newsletter( 'publish' );

		$this->assertSame( 1, wp_verify_nonce( $this->preview_nonce( $post_id ), 'post_preview_' . $post_id ) );

		update_option( Editor_Bootstrap::PUBLIC_TEMPLATE_OPTION, 'minimal' );
		$this->assertNull( $this->preview_nonce( $post_id ), 'The canvas keeps the package behavior.' );
	}

	/**
	 * The nonce in the link the editor gets for previewing unsaved changes.
	 *
	 * @param int $post_id Newsletter ID.
	 * @return string|null
	 */
	private function preview_nonce( $post_id ) {
		$link = get_preview_post_link(
			$post_id,
			[
				'preview_id'    => $post_id,
				'preview_nonce' => wp_create_nonce( 'post_preview_' . $post_id ),
			]
		);
		wp_parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $args );
		return $args['preview_nonce'] ?? null;
	}

	/**
	 * The template core would pick for the current request, decided on
	 * `template_redirect` as on a real page view.
	 *
	 * @return string
	 */
	private function resolve_template() {
		do_action( 'template_redirect' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		return apply_filters( 'single_template', self::THEME_TEMPLATE );
	}

	/**
	 * Set the current user.
	 *
	 * @param string|null $role Role, or null to log out.
	 */
	private function log_in_as( $role ) {
		wp_set_current_user( $role ? self::factory()->user->create( [ 'role' => $role ] ) : 0 );
	}

	/**
	 * Create a newsletter.
	 *
	 * @param string $status Post status.
	 * @return int
	 */
	private function create_newsletter( $status ) {
		return self::factory()->post->create(
			[
				'post_type'   => \Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT,
				'post_status' => $status,
				'meta_input'  => [ 'is_public' => 'publish' === $status ],
			]
		);
	}

	/**
	 * Put the main query on a post.
	 *
	 * @param int $post_id Post ID.
	 */
	private function go_to_post( $post_id ) {
		$args = [
			'post_type' => get_post_type( $post_id ),
			'p'         => $post_id,
		];
		if ( 'draft' === get_post_status( $post_id ) ) {
			$args['preview'] = 'true';
		}
		$this->go_to( add_query_arg( $args, home_url( '/' ) ) );
		$this->assertTrue( is_singular(), 'The main query must be on a single post.' );
	}
}
