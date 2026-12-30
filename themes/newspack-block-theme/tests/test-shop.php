<?php
/**
 * Shop and product template tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Shop;

/**
 * Tests what the shop and product templates leave out, replace and add.
 */
class Test_Shop extends WP_UnitTestCase {
	/**
	 * Loads the WooCommerce mocks.
	 */
	public function set_up() {
		parent::set_up();
		require_once __DIR__ . '/mocks/wc-shop.php';
		$GLOBALS['newspack_block_theme_shop_page']      = 'shop';
		$GLOBALS['newspack_block_theme_wc_conditionals'] = [ 'is_woocommerce' ];
	}

	/**
	 * Resets the request and the mocks.
	 */
	public function tear_down() {
		unset( $GLOBALS['newspack_block_theme_shop_page'], $GLOBALS['newspack_block_theme_wc_conditionals'], $GLOBALS['newspack_block_theme_wc_pages'], $GLOBALS['newspack_block_theme_review_count'], $GLOBALS['newspack_block_theme_upsells'], $GLOBALS['newspack_block_theme_hidden_products'] );
		$_GET = [];
		wp_dequeue_style( Shop::STYLE_HANDLE );
		parent::tear_down();
	}

	/**
	 * Sets how many pages the current list of products has.
	 *
	 * @param int $pages Number of pages.
	 */
	private function set_pages( $pages ) {
		$GLOBALS['wp_query']->max_num_pages = $pages;
	}

	/**
	 * Every pattern of the theme that the shop templates load is registered.
	 */
	public function test_templates_load_registered_patterns() {
		$registry = \WP_Block_Patterns_Registry::get_instance();
		$checked  = 0;
		foreach ( Shop::TEMPLATES as $template ) {
			$markup = file_get_contents( dirname( __DIR__ ) . '/templates/' . $template . '.html' ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
			preg_match_all( '/<!-- wp:pattern {"slug":"(newspack-block-theme\/[^"]+)"/', $markup, $slugs );
			foreach ( $slugs[1] as $slug ) {
				$this->assertTrue( $registry->is_registered( $slug ), $slug );
				++$checked;
			}
		}
		$this->assertGreaterThan( 0, $checked );
	}

	/**
	 * Without WooCommerce the theme's shop templates aren't listed, and an edited one is.
	 */
	public function test_shop_templates_hidden_without_woocommerce() {
		$slugs = wp_list_pluck( get_block_templates(), 'slug' );
		$this->assertContains( 'archive', $slugs );
		$this->assertSame( [], array_intersect( Shop::TEMPLATES, $slugs ) );

		$edited         = new WP_Block_Template();
		$edited->slug   = 'single-product';
		$edited->source = 'custom';
		$this->assertSame( [ $edited ], Shop::hide_shop_templates( [ $edited ], [], 'wp_template' ) );
	}

	/**
	 * The shop stylesheet goes where WooCommerce's own stylesheets go.
	 *
	 * @dataProvider styled_pages
	 *
	 * @param string $conditional WooCommerce conditional that is true.
	 * @param bool   $on_page     Whether the page itself loads the stylesheet.
	 * @param bool   $on_list     Whether a list of products loads it.
	 */
	public function test_styles_follow_woocommerce( $conditional, $on_page, $on_list ) {
		$GLOBALS['newspack_block_theme_wc_conditionals'] = [ $conditional ];

		Shop::enqueue_styles();
		$this->assertSame( $on_page, wp_style_is( Shop::STYLE_HANDLE ) );

		$this->assertSame( 'list', Shop::enqueue_collection_styles( 'list' ) );
		$this->assertSame( $on_list, wp_style_is( Shop::STYLE_HANDLE ) );
	}

	/**
	 * Data provider for test_styles_follow_woocommerce.
	 *
	 * @return array[]
	 */
	public function styled_pages() {
		return [
			'shop'           => [ 'is_woocommerce', true, true ],
			'any other page' => [ '', false, true ],
			'account'        => [ 'is_account_page', false, false ],
		];
	}

	/**
	 * Filters and sorting only show once the products fill more than one page.
	 */
	public function test_tools_follow_the_number_of_pages() {
		$this->set_pages( 1 );
		$this->assertSame( '', Shop::hide_unneeded_tools( 'filters' ) );

		$this->set_pages( 2 );
		$this->assertSame( 'filters', Shop::hide_unneeded_tools( 'filters' ) );
	}

	/**
	 * A reader who filtered or sorted down to one page can still undo it.
	 *
	 * @dataProvider narrowing_params
	 *
	 * @param string $param Request parameter.
	 */
	public function test_tools_stay_once_used( $param ) {
		$this->set_pages( 1 );
		$_GET = [ $param => '1' ];
		$this->assertSame( 'filters', Shop::hide_unneeded_tools( 'filters' ) );
	}

	/**
	 * Data provider for test_tools_stay_once_used.
	 *
	 * @return array[]
	 */
	public function narrowing_params() {
		return [ [ 'categories' ], [ 'min_price' ], [ 'filter_stock_status' ], [ 'orderby' ] ];
	}

	/**
	 * Filters a publisher adds to an ordinary page are left alone.
	 */
	public function test_tools_stay_outside_the_shop() {
		$GLOBALS['newspack_block_theme_shop_page']      = '';
		$GLOBALS['newspack_block_theme_wc_conditionals'] = [];
		$this->set_pages( 1 );
		$this->assertSame( 'filters', Shop::hide_unneeded_tools( 'filters' ) );
	}

	/**
	 * Only the toolbar group goes, not other groups.
	 */
	public function test_only_the_toolbar_is_hidden() {
		$this->set_pages( 1 );
		$this->assertSame( '', Shop::hide_unneeded_toolbar( 'bar', [ 'attrs' => [ 'className' => 'x newspack-shop__toolbar' ] ] ) );
		$this->assertSame( 'bar', Shop::hide_unneeded_toolbar( 'bar', [ 'attrs' => [ 'className' => 'newspack-shop__toolbar-note' ] ] ) );
		$this->assertSame( 'bar', Shop::hide_unneeded_toolbar( 'bar', [ 'attrs' => [] ] ) );
	}

	/**
	 * A filter with one option goes unless it is picked.
	 */
	public function test_single_option_filter() {
		$blank  = '<template data-wp-each--item="context.items"><input type="checkbox"></template>';
		$option = '<input type="checkbox" value="a" data-wp-bind--checked="context.item.selected">';
		$this->assertSame( '', Shop::hide_single_option_filter( $option . $blank ) );
		$this->assertSame( $option . $option . $blank, Shop::hide_single_option_filter( $option . $option . $blank ) );
		$picked = '<input type="checkbox" checked value="a">' . $blank;
		$this->assertSame( $picked, Shop::hide_single_option_filter( $picked ) );
	}

	/**
	 * The button that opens the filters says how many are set.
	 */
	public function test_filter_button_counts_the_filters_set() {
		$filters = '<div class="wc-block-product-filters" data-wp-context="%s"><button class="wc-block-product-filters__open-overlay"><span>Filter products</span></button><span>Other</span></div>';
		$none    = sprintf( $filters, esc_attr( '{"activeFilters":[]}' ) );
		$this->assertSame( $none, Shop::count_active_filters( $none ) );

		$two = Shop::count_active_filters( sprintf( $filters, esc_attr( '{"activeFilters":[{"value":"books"},{"value":"prints"}]}' ) ) );
		$this->assertStringContainsString( '<span>Filter products (2)</span>', str_replace( [ '<span class="newspack-shop__filter-count">', ')</span></span>' ], [ '', ')</span>' ], $two ) );
		$this->assertStringContainsString( '<span>Other</span>', $two );
	}

	/**
	 * WooCommerce's placeholder becomes the publication's name, and the link around it is
	 * skipped by screen readers and the keyboard.
	 */
	public function test_placeholder_becomes_the_publication_name() {
		update_option( 'blogname', 'Smith & Sons' );
		$image  = '<img src="https://example.org/wp-content/plugins/woocommerce/assets/images/placeholder.webp" class="woocommerce-placeholder wp-post-image" data-image-id="0"/>';
		$output = Shop::replace_placeholder( '<div><a href="/p/">' . $image . '</a></div>' );

		$this->assertStringNotContainsString( '<img', $output );
		$this->assertStringContainsString( 'Smith &amp; Sons', $output );
		$this->assertStringContainsString( 'tabindex="-1"', $output );
	}

	/**
	 * Real pictures and a placeholder the publisher chose are kept.
	 */
	public function test_other_pictures_are_kept() {
		$picture = '<a href="/p/"><img src="https://example.org/uploads/mug.jpg" class="wp-post-image" data-image-id="12"/></a>';
		$this->assertSame( $picture, Shop::replace_placeholder( $picture ) );

		$own = '<a href="/p/"><img src="https://example.org/uploads/our-logo.png" class="woocommerce-placeholder" data-image-id="0"/></a>';
		$this->assertSame( $own, Shop::replace_placeholder( $own ) );
	}

	/**
	 * Breadcrumbs go from the shop's first level and lose the product's name on a product.
	 */
	public function test_breadcrumbs_do_not_repeat_the_title() {
		$crumbs = '<nav><a href="/">Home</a> / <a href="/books/">Books</a> / A book</nav>';
		$this->assertSame( '', Shop::trim_breadcrumbs( $crumbs ) );

		$GLOBALS['newspack_block_theme_shop_page'] = 'product';
		$this->assertSame( '<nav><a href="/">Home</a> / <a href="/books/">Books</a></nav>', Shop::trim_breadcrumbs( $crumbs ) );

		$GLOBALS['newspack_block_theme_shop_page'] = 'category';
		$this->assertSame( $crumbs, Shop::trim_breadcrumbs( $crumbs ) );
	}

	/**
	 * The shop comes second in the breadcrumbs, once.
	 */
	public function test_shop_is_in_the_breadcrumbs_once() {
		$shop = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Store',
			]
		);
		$GLOBALS['newspack_block_theme_wc_pages'] = [ 'shop' => $shop ];

		$crumbs = Shop::add_shop_breadcrumb( [ [ 'Home', '/' ], [ 'Books', '/books/' ] ] );
		$this->assertSame( [ 'Home', 'Store', 'Books' ], array_column( $crumbs, 0 ) );
		$this->assertSame( $crumbs, Shop::add_shop_breadcrumb( $crumbs ) );
	}

	/**
	 * A product's button gets a link to the cart, and buttons in lists don't.
	 */
	public function test_cart_link_on_products_only() {
		$GLOBALS['newspack_block_theme_wc_pages'] = [ 'cart' => 5 ];

		$button = '<div data-wp-interactive="woocommerce/product-button"><button class="%s">Add to cart</button></div>';
		$single = sprintf( $button, 'single_add_to_cart_button' );
		$output = Shop::add_cart_link( $single );
		$this->assertStringContainsString( 'href="https://example.org/cart/" hidden', $output );
		$this->assertStringEndsWith( '</div></div>', $output );

		$grouped = Shop::add_cart_link( sprintf( $button, 'product_type_grouped single_add_to_cart_button' ) );
		$this->assertStringContainsString( '!context.hasPressedButton', $grouped );
		$this->assertStringNotContainsString( '!context.hasPressedButton', $output );

		$listed = sprintf( $button, 'add_to_cart_button' );
		$this->assertSame( $listed, Shop::add_cart_link( $listed ) );

		$GLOBALS['newspack_block_theme_wc_pages'] = [];
		$this->assertSame( $single, Shop::add_cart_link( $single ) );
	}

	/**
	 * The link with the number of reviews has a place to go to.
	 */
	public function test_reviews_can_be_linked_to() {
		$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( 'newspack-block-theme/hidden-product-details' );
		$this->assertStringContainsString( 'id="reviews"', $pattern['content'] );
		$this->assertFalse( Shop::has_reviews() );
	}

	/**
	 * Saving a template in the Site Editor keeps what its patterns print, so that must not
	 * depend on the product, the search or the filters of the request.
	 */
	public function test_patterns_do_not_depend_on_the_request() {
		foreach ( [ 'hidden-product-details', 'hidden-shop-products' ] as $pattern ) {
			$GLOBALS['newspack_block_theme_shop_page']    = 'product';
			$GLOBALS['newspack_block_theme_review_count'] = 2;
			$_GET = [ 'categories' => 'books' ];
			$this->go_to( '/?s=mug' );
			$this->assertTrue( is_search() );
			$on_page = $this->get_pattern( $pattern );

			$GLOBALS['newspack_block_theme_shop_page'] = '';
			$_GET                                      = [];
			$this->go_to( '/' );
			$this->assertSame( $on_page, $this->get_pattern( $pattern ), $pattern );
		}
	}

	/**
	 * Markup of one of the theme's patterns.
	 *
	 * @param string $name Pattern name.
	 * @return string
	 */
	private function get_pattern( $name ) {
		ob_start();
		include dirname( __DIR__ ) . '/patterns/' . $name . '.php';
		return ob_get_clean();
	}

	/**
	 * The reviews are open from the start once there are any, and other panels are left
	 * alone.
	 */
	public function test_reviews_open_when_there_are_any() {
		add_filter( 'render_block_core/accordion-item', [ Shop::class, 'open_reviews' ], 10, 2 );
		$GLOBALS['newspack_block_theme_shop_page'] = 'product';
		$this->assertStringContainsString( '"className":"newspack-product__reviews"', $this->get_pattern( 'hidden-product-details' ) );
		$this->assertSame( [ 'false', 'false' ], $this->get_open_panels() );

		$GLOBALS['newspack_block_theme_review_count'] = 2;
		$this->assertSame( [ 'false', 'true' ], $this->get_open_panels() );
		remove_filter( 'render_block_core/accordion-item', [ Shop::class, 'open_reviews' ] );
	}

	/**
	 * Which panels of an accordion with details and reviews are open on the page.
	 *
	 * @return string[]
	 */
	private function get_open_panels() {
		$item = '<!-- wp:accordion-item%1$s --><div class="wp-block-accordion-item%2$s"><!-- wp:accordion-heading --><h3 class="wp-block-accordion-heading"><button type="button" class="wp-block-accordion-heading__toggle">Title</button></h3><!-- /wp:accordion-heading --><!-- wp:accordion-panel --><div role="region" class="wp-block-accordion-panel"></div><!-- /wp:accordion-panel --></div><!-- /wp:accordion-item -->';
		$html = do_blocks( '<!-- wp:accordion --><div role="group" class="wp-block-accordion">' . sprintf( $item, '', '' ) . sprintf( $item, ' {"className":"newspack-product__reviews"}', ' newspack-product__reviews' ) . '</div><!-- /wp:accordion -->' );
		preg_match_all( '/aria-expanded="(true|false)"/', $html, $panels );
		return $panels[1];
	}

	/**
	 * The review form starts closed once there are reviews, opens for a reply, and is in
	 * plain sight before. A message in its place shows right away.
	 */
	public function test_review_form_is_closed_when_there_are_reviews() {
		$GLOBALS['newspack_block_theme_shop_page']    = 'product';
		$GLOBALS['newspack_block_theme_review_count'] = 2;

		$block   = [ 'attrs' => [ 'className' => 'newspack-product__review-form' ] ];
		$details = '<details class="wp-block-details"><summary>Write a review</summary>%s</details>';
		$form    = sprintf( $details, '<form></form>' );
		$this->assertStringContainsString( '"className":"newspack-product__review-form"', $this->get_pattern( 'hidden-product-details' ) );
		$this->assertStringContainsString( '<details class="wp-block-details"><summary class="wp-element-button">', Shop::prepare_review_form( $form, $block ) );
		$this->assertSame( $form, Shop::prepare_review_form( $form, [ 'attrs' => [] ] ) );

		$message = '<p>Only customers who have purchased this product may leave a review.</p>';
		$this->assertSame( $message, Shop::prepare_review_form( sprintf( $details, $message ), $block ) );

		$_GET = [ 'replytocom' => '5' ];
		$this->assertStringContainsString( '<details open', Shop::prepare_review_form( $form, $block ) );

		$GLOBALS['newspack_block_theme_review_count'] = 0;
		$this->assertSame( '<form></form>', Shop::prepare_review_form( $form, $block ) );
	}

	/**
	 * An empty shop, an empty category, a search and a filtered list each keep their own
	 * message.
	 */
	public function test_empty_messages_differ() {
		$this->go_to( '/' );
		$this->assertSame( [ 'shop' ], $this->get_shown_messages() );

		$GLOBALS['newspack_block_theme_shop_page'] = 'category';
		$this->assertSame( [ 'archive' ], $this->get_shown_messages() );

		$this->go_to( '/?s=mug' );
		$this->assertSame( [ 'search' ], $this->get_shown_messages() );

		$_GET = [
			's'          => 'mug',
			'categories' => 'books',
		];
		$this->assertSame( [ 'filtered' ], $this->get_shown_messages() );

		$this->assertSame( 'x', Shop::pick_empty_message( 'x', [ 'attrs' => [ 'className' => 'is-search' ] ] ) );
	}

	/**
	 * Which of the messages in the pattern stay.
	 *
	 * @return string[]
	 */
	private function get_shown_messages() {
		preg_match_all( '/"className":"(newspack-shop__empty is-([a-z]+))"/', $this->get_pattern( 'hidden-shop-products' ), $messages );
		$this->assertCount( 4, $messages[1] );
		return array_values( array_filter( $messages[2], fn( $state ) => 'x' === Shop::pick_empty_message( 'x', [ 'attrs' => [ 'className' => "newspack-shop__empty is-$state" ] ] ) ) );
	}

	/**
	 * The products the publisher linked replace the related ones, as long as readers can
	 * see any of them.
	 */
	public function test_upsells_replace_related_products() {
		$this->assertSame( [ 1, 2 ], Shop::prefer_upsells( [ 1, 2 ], 9 ) );

		$GLOBALS['newspack_block_theme_upsells']         = [ 5, 6, 7 ];
		$GLOBALS['newspack_block_theme_hidden_products'] = [ 5 ];
		$this->assertSame( [ 6, 7 ], Shop::prefer_upsells( [ 1, 2 ], 9 ) );

		$GLOBALS['newspack_block_theme_hidden_products'] = [ 5, 6, 7 ];
		$this->assertSame( [ 1, 2 ], Shop::prefer_upsells( [ 1, 2 ], 9 ) );
	}

	/**
	 * On a category page, a product only shows its categories when it has another one.
	 */
	public function test_category_is_not_repeated_on_its_own_page() {
		register_taxonomy( 'product_cat', 'post' );
		$books  = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$prints = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$post   = self::factory()->post->create();
		$block  = [ 'attrs' => [ 'term' => 'product_cat' ] ];
		wp_set_object_terms( $post, [ $books ], 'product_cat' );
		$this->go_to( get_term_link( $books, 'product_cat' ) );
		$GLOBALS['post'] = get_post( $post ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The product in the list.
		$this->assertSame( $books, get_queried_object_id() );

		$this->assertSame( 'Books', Shop::hide_repeated_category( 'Books', $block ) );
		$GLOBALS['newspack_block_theme_shop_page'] = 'category';
		$this->assertSame( '', Shop::hide_repeated_category( 'Books', $block ) );
		$this->assertSame( 'Tag', Shop::hide_repeated_category( 'Tag', [ 'attrs' => [ 'term' => 'product_tag' ] ] ) );

		wp_set_object_terms( $post, [ $books, $prints ], 'product_cat' );
		$this->assertSame( 'Books, Prints', Shop::hide_repeated_category( 'Books, Prints', $block ) );
		unregister_taxonomy( 'product_cat' );
	}
}
