<?php
/**
 * My Account drawer: the side drawer a signed-in user opens from the account
 * link or the My Account button, instead of going to the My Account page.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * My Account drawer.
 */
final class My_Account_Drawer {
	/**
	 * The drawer's element ID, which its triggers point to with aria-controls.
	 */
	const ELEMENT_ID = 'newspack-reader-account-drawer';

	/**
	 * Initialize hooks.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init(): void {
		\add_action( 'wp_footer', [ __CLASS__, 'render' ] );
	}

	/**
	 * Whether the current request gets the drawer: any signed-in user, as anyone
	 * signed in sees the My Account button. The drawer's script ships with the sign-in
	 * modal's, so a page without the sign-in modal gets no drawer either.
	 *
	 * @return bool
	 */
	public static function should_render(): bool {
		if ( \is_admin() || ! \is_user_logged_in() || ! Reader_Activation::is_enabled() ) {
			return false;
		}
		if ( ! Reader_Activation::should_render_auth_modal() ) {
			return false;
		}
		if ( My_Account::is_account_page() || empty( My_Account::get_endpoint_url() ) ) {
			return false;
		}
		/**
		 * Filters whether signed-in readers get the My Account drawer. When false, the account
		 * link and the My Account button go to the My Account page.
		 *
		 * @param bool $should_render Whether to render the drawer.
		 */
		return (bool) \apply_filters( 'newspack_my_account_drawer_enabled', true );
	}

	/**
	 * The My Account pages the reader can go to, in the order of the My Account
	 * navigation, keyed by endpoint. Tabs the My Account page hides from this reader
	 * are left out here too. The account menu filters run on every signed-in page view
	 * because of this, so callbacks on them should stay cheap.
	 *
	 * @return array<string, array{label: string, url: string}>
	 */
	public static function get_menu_items(): array {
		if ( My_Account::woocommerce_owns_shell() && function_exists( 'wc_get_account_menu_items' ) ) {
			$tabs = \wc_get_account_menu_items();
		} else {
			$tabs = My_Account::get_tabs();
		}
		unset( $tabs['customer-logout'] );

		$items = [];
		foreach ( $tabs as $endpoint => $label ) {
			$items[ $endpoint ] = [
				'label' => (string) $label,
				'url'   => My_Account::get_endpoint_url( (string) $endpoint ),
			];
		}
		return $items;
	}

	/**
	 * Where signing out goes, as on the My Account page.
	 *
	 * @return string
	 */
	public static function get_sign_out_url(): string {
		if ( My_Account::woocommerce_owns_shell() && function_exists( 'wc_get_account_endpoint_url' ) ) {
			return \wp_logout_url( \wc_get_account_endpoint_url( 'customer-logout' ) );
		}
		return \wp_logout_url( \home_url( '/' ) );
	}

	/**
	 * The name the drawer greets the reader by: their first name, else a display name
	 * they chose, else their email address.
	 *
	 * @param \WP_User $user The reader.
	 * @return string
	 */
	public static function get_reader_name( \WP_User $user ): string {
		$first_name = trim( (string) $user->first_name );
		if ( '' !== $first_name ) {
			return $first_name;
		}
		$display_name = trim( (string) $user->display_name );
		if ( '' !== $display_name && ! Reader_Activation::reader_has_generic_display_name( $user->ID ) ) {
			return $display_name;
		}
		return (string) $user->user_email;
	}

	/**
	 * Render the drawer.
	 */
	public static function render(): void {
		if ( ! self::should_render() ) {
			return;
		}
		$user = \wp_get_current_user();
		if ( ! $user->exists() ) {
			return;
		}
		// The drawer carries this user's name and email, so this page must never be page-cached, whatever cookies the request came with.
		if ( function_exists( 'batcache_cancel' ) ) {
			\batcache_cancel();
		}

		$name         = self::get_reader_name( $user );
		$items        = self::get_menu_items();
		$footer_items = \apply_filters( 'newspack_my_account_navigation_footer_items', [] );
		?>
		<dialog id="<?php echo \esc_attr( self::ELEMENT_ID ); ?>" class="newspack-ui newspack-ui__modal-container newspack-ui__modal-container--drawer newspack-reader-account-drawer" data-state="closed" aria-label="<?php \esc_attr_e( 'My Account', 'newspack-plugin' ); ?>">
			<div class="newspack-ui__modal-container__overlay"></div>
			<div class="newspack-ui__modal">
				<header class="newspack-ui__modal__header">
					<div class="newspack-reader-account-drawer__identity">
						<h2><?php echo \esc_html( $name ); ?></h2>
						<?php if ( $name !== $user->user_email ) : ?>
							<p class="newspack-reader-account-drawer__email newspack-ui__font--xs"><?php echo str_replace( '@', '@<wbr>', \esc_html( $user->user_email ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
						<?php endif; ?>
					</div>
					<button class="newspack-ui__button newspack-ui__button--icon newspack-ui__button--ghost newspack-ui__modal__close">
						<span class="screen-reader-text"><?php \esc_html_e( 'Close', 'newspack-plugin' ); ?></span>
						<?php Newspack_UI_Icons::print_svg( 'close' ); ?>
					</button>
				</header>
				<section class="newspack-ui__modal__content">
					<?php if ( ! empty( $items ) ) : ?>
						<nav aria-label="<?php \esc_attr_e( 'Account pages', 'newspack-plugin' ); ?>">
							<ul class="newspack-reader-account-drawer__list newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-half">
								<?php foreach ( $items as $endpoint => $item ) : ?>
									<li class="newspack-reader-account-drawer__item--<?php echo \esc_attr( $endpoint ); ?>">
										<a class="newspack-ui__button newspack-ui__button--ghost" href="<?php echo \esc_url( $item['url'] ); ?>"><?php echo \esc_html( $item['label'] ); ?></a>
									</li>
								<?php endforeach; ?>
							</ul>
						</nav>
					<?php endif; ?>
				</section>
				<footer class="newspack-ui__modal__footer">
					<?php if ( ! empty( $footer_items ) && is_array( $footer_items ) ) : ?>
						<ul class="newspack-reader-account-drawer__footer-list newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1">
							<?php foreach ( $footer_items as $footer_item ) : ?>
								<?php
								if ( empty( $footer_item['url'] ) || empty( $footer_item['label'] ) ) {
									continue;
								}
								?>
								<li><a href="<?php echo \esc_url( $footer_item['url'] ); ?>"><?php echo \esc_html( $footer_item['label'] ); ?></a></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
					<div class="newspack-reader-account-drawer__sign-out">
						<a class="newspack-ui__button newspack-ui__button--ghost" href="<?php echo \esc_url( self::get_sign_out_url() ); ?>">
							<?php \esc_html_e( 'Sign out', 'newspack-plugin' ); ?>
							<?php Newspack_UI_Icons::print_svg( 'logout' ); ?>
						</a>
					</div>
				</footer>
			</div>
		</dialog>
		<?php
	}
}
My_Account_Drawer::init();
