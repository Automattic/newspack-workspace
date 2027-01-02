<?php
/**
 * Newspack "My Account" customizations v1.x.x.
 *
 * @package Newspack
 */

namespace Newspack;

use Newspack\Group_Subscription;
use Newspack\Memberships;
use Newspack\Reader_Activation;
use Newspack\Reader_Data;
use Newspack\WooCommerce_Connection;
use Newspack\WooCommerce_My_Account;
use Newspack\Newspack_UI;

defined( 'ABSPATH' ) || exit;

/**
 * Newspack "My Account" customizations v1.x.x.
 */
class My_Account_UI_V1 {
	/**
	 * Initialize.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init() {
		\add_filter( 'page_template', [ __CLASS__, 'page_template' ], 11 );
		\add_filter( 'body_class', [ __CLASS__, 'add_body_class' ] );
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ], 11 );
		\add_filter( 'wc_get_template', [ __CLASS__, 'wc_get_template' ], 1, 5 );
		\add_filter( 'wc_get_template', [ __CLASS__, 'wc_get_notice_template' ], 11, 2 );
		\add_action( 'wp', [ __CLASS__, 'remove_related_subscriptions' ] );
		\add_filter( 'woocommerce_account_menu_items', [ __CLASS__, 'my_account_menu_items' ], 1001 );
		\add_filter( 'woocommerce_endpoint_subscriptions_title', [ __CLASS__, 'subscriptions_endpoint_title' ], 20 );
		\add_filter( 'woocommerce_account_menu_item_classes', [ __CLASS__, 'menu_item_classes' ], 11, 2 );
		\add_filter( 'newspack_myaccount_required_fields', [ __CLASS__, 'account_settings_required_fields' ] );
		\add_action( 'newspack_woocommerce_after_edit_account_form', [ __CLASS__, 'delete_account_modal' ] );
		\add_action( 'newspack_after_delete_account', [ __CLASS__, 'handle_after_delete_account' ] );
		\add_action( 'woocommerce_customer_changed_subscription_to_cancelled', [ __CLASS__, 'use_cancelled_notice' ] );
		\add_action( 'woocommerce_customer_changed_subscription_to_active', [ __CLASS__, 'use_donation_reactivated_notice' ] );
		\add_action( 'wp_footer', [ __CLASS__, 'add_after_delete_account_notice' ] );
		\add_action( 'woocommerce_subscription_details_table', [ __CLASS__, 'cancel_subscription_modal' ] );
		\add_filter( 'query_vars', [ __CLASS__, 'query_vars' ] );
		\add_filter( 'option_woocommerce_myaccount_add_payment_method_endpoint', [ __CLASS__, 'add_payment_method_endpoint' ] );
		\add_filter( 'default_option_woocommerce_myaccount_add_payment_method_endpoint', [ __CLASS__, 'add_payment_method_endpoint' ] );
		\add_action( 'template_redirect', [ __CLASS__, 'redirect_payment_information_endpoint' ] );
		\add_action( 'template_redirect', [ __CLASS__, 'redirect_empty_orders_endpoint' ] );
		\add_action( 'template_redirect', [ __CLASS__, 'redirect_empty_payment_methods_endpoint' ] );
		\add_action( 'newspack_woocommerce_after_account_payment_methods', [ __CLASS__, 'add_payment_method_modal' ] );
		\add_action( 'newspack_woocommerce_after_account_payment_methods', [ __CLASS__, 'delete_payment_method_modals' ] );
		\add_action( 'newspack_woocommerce_after_account_addresses', [ __CLASS__, 'add_address_modals' ] );
		\add_action( 'newspack_woocommerce_after_account_addresses', [ __CLASS__, 'delete_address_modals' ] );
		\add_action( 'woocommerce_after_save_address_validation', [ __CLASS__, 'handle_delete_address_submission' ], 10, 4 );
		\add_filter( 'woocommerce_address_to_edit', [ __CLASS__, 'reorder_address_fields' ], PHP_INT_MAX, 2 );
		\add_action( 'woocommerce_account_content', [ __CLASS__, 'render_content_around_shortcode' ], 0 );
		\add_action( 'newspack_subscription_header', [ __CLASS__, 'render_subscription_header' ] );
		\add_filter( 'woocommerce_my_subscriptions_payment_method', [ __CLASS__, 'formatted_payment_method' ], 10, 2 );
		\add_action( 'woocommerce_account_content', [ __CLASS__, 'render_page_back_link' ], -1 );
		\add_action( 'woocommerce_account_content', [ __CLASS__, 'render_page_title' ], 1 );
		\add_action( 'woocommerce_account_content', [ __CLASS__, 'print_urgent_notices' ], 2 );
		\add_action( 'woocommerce_my_account_my_orders_column_order-status', [ __CLASS__, 'render_order_status_column' ] );
		\add_action( 'woocommerce_my_account_my_orders_column_order-number', [ __CLASS__, 'render_order_number_column' ] );
		\add_filter( 'woocommerce_account_orders_columns', [ __CLASS__, 'orders_columns' ] );
		\add_action( 'woocommerce_account_content', [ __CLASS__, 'cancel_order_modal' ], 20 );
	}

	/**
	 * Render My Account pages with a no-header/no-footer page template.
	 *
	 * @param string $template The template.
	 * @return string The template file path.
	 */
	public static function page_template( $template ) {
		// Only in My Account.
		if ( ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return $template;
		}

		// Only if the user is logged in.
		if ( ! \is_user_logged_in() ) {
			return $template;
		}

		return __DIR__ . '/templates/v1/my-account.php';
	}

	/**
	 * Add a body class to the My Account page.
	 *
	 * @param array $classes The body classes.
	 * @return array The body classes.
	 */
	public static function add_body_class( $classes ) {
		// Only in My Account.
		if ( ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return $classes;
		}

		if ( is_user_logged_in() ) {
			$classes[] = 'newspack-ui';
		}
		$classes[] = 'newspack-my-account';
		$classes[] = 'newspack-my-account--v1';
		if ( ! \is_user_logged_in() ) {
			$classes[] = 'newspack-my-account--logged-out';
		} else {
			$classes[] = 'newspack-my-account--logged-in';
		}
		return $classes;
	}

	/**
	 * Enqueue assets.
	 */
	public static function enqueue_assets() {
		if ( ! function_exists( 'wc_get_account_endpoint_url' ) ) {
			return;
		}
		$script_data = [
			'myAccountUrl'     => wc_get_account_endpoint_url( 'dashboard' ),
			'donationsUrl'     => wc_get_account_endpoint_url( My_Account_Donations::get_host_endpoint() ),
			'paymentReturnUrl' => My_Account_Payment_Return::get_base_url(),
			'labels'           => [
				'resubscribe_title'           => __( 'Renew subscription', 'newspack-plugin' ),
				'renewal_early_title'         => __( 'Renew subscription early', 'newspack-plugin' ),
				'change_payment_method_title' => __( 'Change payment method', 'newspack-plugin' ),
				'switch_subscription_title'   => __( 'Change subscription', 'newspack-plugin' ),
				'invite_link_copied'          => __( 'Invite link copied.', 'newspack-plugin' ),
				'invite_link_regenerated'     => __( 'New invite link copied. Any older link no longer works.', 'newspack-plugin' ),
				'invite_link_copy_failed'     => __( 'Couldn\'t copy the invite link to your clipboard. Copy it manually:', 'newspack-plugin' ),
				'invite_link_disabled'        => __( 'Invite link disabled. You can create a new link any time.', 'newspack-plugin' ),
				'group_name_updated'          => __( 'Name updated.', 'newspack-plugin' ),
			],
			'rest'             => [
				'base_url'   => get_rest_url(),
				'nonce'      => wp_create_nonce( 'wp_rest' ),
				'namespaces' => [
					'group' => Group_Subscription_API::NAMESPACE,
				],
			],
		];

		// Only in My Account.
		if ( ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			\wp_enqueue_script(
				'newspack-account-frontend',
				\Newspack\Newspack::plugin_url() . '/dist/account-frontend.js',
				[],
				\Newspack\Newspack::asset_version( 'account-frontend' ),
				[
					'in_footer' => true,
					'strategy'  => 'defer',
				]
			);
			\wp_localize_script(
				'newspack-account-frontend',
				'newspackMyAccountV1',
				$script_data
			);
		} else {
			\wp_enqueue_script(
				'newspack-my-account-v1',
				\Newspack\Newspack::plugin_url() . '/dist/my-account-v1.js',
				[ 'newspack-ui' ],
				\Newspack\Newspack::asset_version( 'my-account-v1' ),
				[
					'in_footer' => true,
					'strategy'  => 'defer',
				]
			);
			\wp_localize_script(
				'newspack-my-account-v1',
				'newspackMyAccountV1',
				$script_data
			);

			// Dequeue styles from the Newspack theme first, for a fresh start.
			\wp_dequeue_style( 'newspack-woocommerce-style' );
			\wp_enqueue_style(
				'newspack-my-account-v1',
				\Newspack\Newspack::plugin_url() . '/dist/my-account-v1.css',
				[],
				\Newspack\Newspack::asset_version( 'my-account-v1' )
			);
		}
	}

	/**
	 * Whether to override WooCommerce notice templates with the v1 versions: inline
	 * error and info notices for signed-in readers, snackbars for success notices
	 * and for the signed-out account forms, which sit outside newspack-ui.
	 *
	 * Only applies on My Account pages after the main query has run.
	 *
	 * @return bool
	 */
	private static function should_override_notice_template() {
		return function_exists( 'is_account_page' )
			&& function_exists( 'did_action' )
			&& \did_action( 'wp' )
			&& \is_account_page();
	}

	/**
	 * Queue WooCommerce notices as snackbars, which print in their own newspack-ui
	 * container. Errors and urgent notices stay until dismissed.
	 *
	 * @param array[] $notices WooCommerce notices, each with `notice` and `data` keys.
	 * @param string  $type    Notice type: success, info, warning or error.
	 */
	public static function add_snackbar_notices( array $notices, string $type ): void {
		foreach ( $notices as $notice ) {
			$is_urgent = \apply_filters( 'newspack_ui_notice_is_urgent', false, $notice['notice'] );
			Newspack_UI::add_notice(
				$notice['notice'],
				[
					'id'             => uniqid( 'newspack-myaccount-' . $type . '-' ),
					'type'           => 'info' === $type && $is_urgent ? 'warning' : $type,
					'autohide'       => 'error' !== $type && ! $is_urgent,
					'active_on_load' => true,
				]
			);
		}
	}

	/**
	 * Take the urgent notices out of WooCommerce's queue and print them inline, so
	 * they sit under the page title on classic and block themes alike. The
	 * subscription page titles itself in its header, so they follow that header.
	 */
	public static function print_urgent_notices(): void {
		if ( ! function_exists( 'wc_get_notices' ) || ! function_exists( 'wc_set_notices' ) ) {
			return;
		}
		$urgent    = [];
		$remaining = [];
		foreach ( \wc_get_notices() as $type => $notices ) {
			foreach ( (array) $notices as $notice ) {
				$message = is_array( $notice ) ? ( $notice['notice'] ?? '' ) : (string) $notice;
				if ( \apply_filters( 'newspack_ui_notice_is_urgent', false, $message ) ) {
					$urgent[] = is_array( $notice ) ? $notice : [
						'notice' => $message,
						'data'   => [],
					];
				} else {
					$remaining[ $type ][] = $notice;
				}
			}
		}
		if ( empty( $urgent ) ) {
			return;
		}
		\wc_set_notices( $remaining );
		if ( \get_query_var( 'view-subscription' ) ) {
			\add_action(
				'newspack_woocommerce_after_subscription_header',
				function() use ( $urgent ) {
					self::render_notice_template( $urgent );
				}
			);
			return;
		}
		self::render_notice_template( $urgent );
	}

	/**
	 * Render notices through the v1 notice template, which prints urgent notices
	 * inline. Included directly, since block themes swap WooCommerce's own notice
	 * templates for theirs.
	 *
	 * @param array[] $notices WooCommerce notices, each with `notice` and `data` keys.
	 */
	private static function render_notice_template( array $notices ): void {
		include __DIR__ . '/templates/v1/notices/notice.php';
	}

	/**
	 * WC's page templates hijacking.
	 *
	 * @param string $template      Template path.
	 * @param string $template_name Template name.
	 * @param array  $args          Template arguments.
	 */
	public static function wc_get_template( $template, $template_name, $args = [] ) {
		switch ( $template_name ) {
			case 'myaccount/dashboard.php':
				return My_Account_Overview::is_shown_to_current_reader() ? __DIR__ . '/templates/v1/overview.php' : $template;
			case 'myaccount/navigation.php':
				return __DIR__ . '/templates/v1/navigation.php';
			case 'myaccount/form-edit-account.php':
				return __DIR__ . '/templates/v1/account-settings.php';
			case 'myaccount/payment-methods.php':
				return __DIR__ . '/templates/v1/payment-information.php';
			case 'myaccount/form-edit-address.php':
				return __DIR__ . '/templates/v1/form-edit-address.php';
			case 'myaccount/my-subscriptions.php':
				return __DIR__ . '/templates/v1/my-subscriptions.php';
			case 'myaccount/my-donations.php':
				return __DIR__ . '/templates/v1/my-donations.php';
			case 'myaccount/view-order.php':
				return __DIR__ . '/templates/v1/view-order.php';
			case 'myaccount/view-subscription.php':
				return __DIR__ . '/templates/v1/view-subscription.php';
			case 'myaccount/subscription-details.php':
				return __DIR__ . '/templates/v1/subscription-details.php';
			case 'myaccount/subscription-totals-table.php':
				return __DIR__ . '/templates/v1/subscription-totals-table.php';
			case 'myaccount/related-orders.php':
				return __DIR__ . '/templates/v1/related-orders.php';
			case 'myaccount/orders.php':
				return __DIR__ . '/templates/v1/orders.php';
			case 'myaccount/group-picker.php':
				return __DIR__ . '/templates/v1/group-picker.php';
			case 'myaccount/group.php':
				return __DIR__ . '/templates/v1/group.php';
			case 'myaccount/group-subscription-members.php':
				return __DIR__ . '/templates/v1/group-subscription-members.php';
			case 'order/order-again.php':
				return __DIR__ . '/templates/v1/order-again.php';
			case 'order/order-details-customer.php':
				if ( ! function_exists( 'is_wc_endpoint_url' ) || ! \is_wc_endpoint_url( 'view-order' ) ) {
					return $template;
				}
				if ( self::is_gift_address_withheld( $args['order'] ?? null ) ) {
					return $template;
				}
				return __DIR__ . '/templates/v1/order-details-customer.php';
			default:
				return $template;
		}
	}

	/**
	 * Whether the order's shipping address belongs to a gift recipient and is
	 * withheld from the purchaser viewing it (WooCommerce Subscriptions 9.4+).
	 * Gifting swaps in its own template for these on the same hook and
	 * priority, so ours must not replace it, or the purchaser sees the
	 * recipient's address.
	 *
	 * @param \WC_Order|null $order The order being viewed.
	 * @return bool
	 */
	private static function is_gift_address_withheld( $order ) {
		return is_a( $order, 'WC_Order' )
			&& class_exists( 'WCSG_Recipient_Addresses' )
			&& method_exists( 'WCSG_Recipient_Addresses', 'is_shipping_address_withheld' )
			&& \WCSG_Recipient_Addresses::is_shipping_address_withheld( $order, \get_current_user_id() );
	}

	/**
	 * Use the v1 notice templates on My Account pages. Hooked after WooCommerce
	 * Blocks swaps in its own notice templates on block themes, so both kinds of
	 * theme print the same notices.
	 *
	 * @param string $template      Template path.
	 * @param string $template_name Template name.
	 * @return string Template path.
	 */
	public static function wc_get_notice_template( $template, $template_name ) {
		if ( ! in_array( $template_name, [ 'notices/error.php', 'notices/notice.php', 'notices/success.php' ], true ) || ! self::should_override_notice_template() ) {
			return $template;
		}
		return __DIR__ . '/templates/v1/' . $template_name;
	}

	/**
	 * Add query var for the "Payment Information" page.
	 *
	 * @param array $vars Query var.
	 *
	 * @return array
	 */
	public static function query_vars( $vars ) {
		$vars[] = 'add-payment-method';
		return $vars;
	}

	/**
	 * Modify nav menu items.
	 *
	 * @param array $items Menu items.
	 * @return array Modified menu items.
	 */
	public static function my_account_menu_items( $items ) {
		// Remove logout menu item (to be replaced in our custom template).
		unset( $items['customer-logout'] );

		// Rename "Payment Methods" to "Payment information".
		if ( isset( $items['payment-methods'] ) ) {
			$items['payment-methods'] = __( 'Payment information', 'newspack-plugin' );
		}

		// Rename singular "My Subscription" to "Subscription" while keeping plural "Subscriptions" as-is.
		// Compare against WooCommerce Subscriptions' translated string so this also works in non-English sites.
		if ( isset( $items['subscriptions'] ) && __( 'My Subscription', 'woocommerce-subscriptions' ) === $items['subscriptions'] ) {
			$items['subscriptions'] = __( 'Subscription', 'newspack-plugin' );
		}

		// Remove "Addresses" (replaced by custom "Payment information" page).
		unset( $items['edit-address'] );

		// Hide "Orders" when it would list nothing — even admins/non-readers shouldn't see a tab
		// that only renders the "No order has been made yet" empty state. Donations and
		// subscription payments are listed on their own pages, not here.
		if ( isset( $items['orders'] ) && ! self::current_user_has_listed_orders() ) {
			unset( $items['orders'] );
		}

		if ( isset( $items['subscriptions'] ) ) {
			if ( ! My_Account_Donations::current_user_has_subscriptions_page() ) {
				unset( $items['subscriptions'] );
			} elseif ( self::lists_one_subscription() ) {
				$items['subscriptions'] = __( 'Subscription', 'newspack-plugin' );
			}
		}

		// Hide "Payment information" for group members who have no orders of their own —
		// they're accessing content via someone else's subscription.
		if ( isset( $items['payment-methods'] ) && self::should_suppress_payment_information() ) {
			unset( $items['payment-methods'] );
		}

		// Sidebar entry for native group management. Shown to a manager of at least one group,
		// under the same `Memberships::is_active()` suppression as the rest of the
		// group-subscription UI.
		// Inserted immediately after Subscriptions so the two related entries stay adjacent.
		if ( ! Memberships::is_active() ) {
			$managed = Group_Subscription::get_managed_subscriptions_for_user( \get_current_user_id() );
			$count   = count( $managed );
			if ( $count > 0 ) {
				$label_variant = $count > 1 ? 'plural' : 'singular';
				$group_entry   = [ 'group' => Group_Subscription::get_label( $label_variant ) ];
				if ( isset( $items['subscriptions'] ) ) {
					$position = array_search( 'subscriptions', array_keys( $items ), true );
					$items    = array_merge(
						array_slice( $items, 0, $position + 1, true ),
						$group_entry,
						array_slice( $items, $position + 1, null, true )
					);
				} else {
					$items = array_merge( $items, $group_entry );
				}
			}
		}

		if ( isset( $items['dashboard'] ) && My_Account_Overview::is_enabled() ) {
			return self::order_overview_menu( $items );
		}
		return self::position_donations_menu_item( $items );
	}

	/**
	 * The menu order with the Overview: the Overview first, then Newsletters, then what
	 * the reader has (subscriptions with their group page, donations), then the records
	 * and billing behind them, and Account settings last.
	 *
	 * @param array $items Menu items.
	 * @return array Menu items.
	 */
	private static function order_overview_menu( array $items ): array {
		$order = [
			'dashboard',
			'newsletters',
			'subscriptions',
			'group',
			My_Account_Donations::get_host_endpoint(),
			'orders',
			'payment-methods',
		];
		$ordered = [];
		foreach ( $order as $key ) {
			if ( isset( $items[ $key ] ) ) {
				$ordered[ $key ] = $items[ $key ];
			}
		}
		$ordered += array_diff_key( $items, [ 'edit-account' => true ] );
		if ( isset( $items['edit-account'] ) ) {
			$ordered['edit-account'] = $items['edit-account'];
		}
		return $ordered;
	}

	/**
	 * Place "Donations", or the integration page that hosts donations, directly before
	 * "Subscriptions", whatever position the integration declared. Without
	 * "Subscriptions", it takes that place: after "Account settings" and "Newsletters".
	 *
	 * @param array $items Menu items.
	 * @return array Menu items.
	 */
	private static function position_donations_menu_item( array $items ): array {
		$donations = My_Account_Donations::get_host_endpoint();
		if ( ! isset( $items[ $donations ] ) ) {
			return $items;
		}
		$entry = [ $donations => $items[ $donations ] ];
		unset( $items[ $donations ] );
		$keys = array_keys( $items );
		if ( isset( $items['subscriptions'] ) ) {
			$position = array_search( 'subscriptions', $keys, true );
		} else {
			$position = 0;
			foreach ( [ 'newsletters', 'edit-account' ] as $candidate ) {
				if ( isset( $items[ $candidate ] ) ) {
					$position = array_search( $candidate, $keys, true ) + 1;
					break;
				}
			}
		}
		return array_merge(
			array_slice( $items, 0, $position, true ),
			$entry,
			array_slice( $items, $position, null, true )
		);
	}

	/**
	 * Whether a menu item is the current page. A single subscription or order highlights
	 * the section that lists it: Donations, Subscriptions or Orders.
	 *
	 * @param string $endpoint Menu item endpoint.
	 * @return bool
	 */
	public static function is_current_menu_item( $endpoint ): bool {
		$section = My_Account_Donations::get_current_section();
		if ( null !== $section ) {
			return $section === $endpoint;
		}
		return function_exists( 'wc_is_current_account_menu_item' ) && \wc_is_current_account_menu_item( $endpoint );
	}

	/**
	 * Mark the section of a single subscription or order page as the active menu item.
	 *
	 * @param string[] $classes  Menu item classes.
	 * @param string   $endpoint Menu item endpoint.
	 * @return string[]
	 */
	public static function menu_item_classes( $classes, $endpoint ) {
		$section = My_Account_Donations::get_current_section();
		if ( null === $section ) {
			return $classes;
		}
		$classes = array_values( array_diff( (array) $classes, [ 'is-active' ] ) );
		if ( $section === $endpoint ) {
			$classes[] = 'is-active';
		}
		return $classes;
	}

	/**
	 * Where a single subscription or order page's back link goes: the section that lists it,
	 * when that section is in the menu.
	 *
	 * @param \WC_Order|\WC_Subscription $order Order or subscription.
	 * @return array{url: string, label: string}|null
	 */
	public static function get_back_link( $order ): ?array {
		$section = My_Account_Donations::get_section( $order );
		if ( ! isset( \wc_get_account_menu_items()[ $section ] ) ) {
			return null;
		}
		$labels = [
			My_Account_Donations::get_host_endpoint() => __( 'Back to donations', 'newspack-plugin' ),
			'subscriptions'                           => self::lists_one_subscription() ? __( 'Back to subscription', 'newspack-plugin' ) : __( 'Back to subscriptions', 'newspack-plugin' ),
			'orders'                                  => __( 'Back to orders', 'newspack-plugin' ),
		];
		return [
			'url'   => \wc_get_account_endpoint_url( $section ),
			'label' => $labels[ $section ],
		];
	}

	/**
	 * Name the Subscriptions page in the browser tab as its menu item and heading are: for
	 * one subscription when the page lists one.
	 *
	 * @param string $title Endpoint title.
	 * @return string
	 */
	public static function subscriptions_endpoint_title( $title ) {
		if ( __( 'Subscriptions', 'woocommerce-subscriptions' ) === $title && self::lists_one_subscription() ) {
			return __( 'Subscription', 'newspack-plugin' );
		}
		return $title;
	}

	/**
	 * Whether the reader has one subscription to list, so the Subscriptions page is named
	 * for it.
	 *
	 * @return bool
	 */
	private static function lists_one_subscription(): bool {
		$user_id = \get_current_user_id();
		return (bool) My_Account_Donations::get_single_subscription( $user_id ) || My_Account_Gift_Subscriptions::lists_one_subscription( $user_id );
	}

	/**
	 * Where a page's back link goes: a single subscription, order or group page links back to
	 * the list that holds it.
	 *
	 * @param string|null $endpoint The page's My Account endpoint. Defaults to the current one.
	 * @param mixed       $value    The endpoint's value, such as a subscription ID. Defaults to the current one.
	 * @return array{url: string, label: string}|null
	 */
	public static function get_page_back_link( ?string $endpoint = null, mixed $value = null ): ?array {
		if ( null === $endpoint ) {
			if ( ! function_exists( 'WC' ) || ! \WC()->query ) {
				return null;
			}
			$endpoint = (string) \WC()->query->get_current_endpoint();
			$value    = \get_query_var( $endpoint );
		}
		$id = \absint( $value );
		if ( 'view-subscription' === $endpoint && function_exists( 'wcs_get_subscription' ) ) {
			$subscription = \wcs_get_subscription( $id );
			if ( ! $subscription || ! \current_user_can( 'view_order', $subscription->get_id() ) || ! WooCommerce_Subscriptions::get_subscription_product_id( $subscription ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's meta capability, checked the same way by the view-subscription endpoint.
				return null;
			}
			if ( 'subscriptions' === My_Account_Donations::get_section( $subscription ) && My_Account_Donations::get_single_subscription( \get_current_user_id() ) ) {
				return null;
			}
			return self::get_back_link( $subscription );
		}
		if ( 'view-order' === $endpoint ) {
			$order = $id ? \wc_get_order( $id ) : false;
			return $order && \current_user_can( 'view_order', $id ) ? self::get_back_link( $order ) : null; // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's meta capability, checked the same way by the view-order endpoint.
		}
		if ( Group_Subscription_MyAccount::GROUP_ENDPOINT === $endpoint ) {
			$subscription = WooCommerce_Subscriptions::sanitize_subscription( $id );
			$user_id      = \get_current_user_id();
			if ( ! $subscription || ! Group_Subscription::user_is_manager( $user_id, $subscription ) || count( Group_Subscription::get_managed_subscriptions_for_user( $user_id ) ) < 2 ) {
				return null;
			}
			return [
				'url'   => \wc_get_endpoint_url( Group_Subscription_MyAccount::GROUP_ENDPOINT, '', \wc_get_page_permalink( 'myaccount' ) ),
				'label' => sprintf(
					/* translators: %s: lowercase plural group label (e.g. "groups", "teams"). */
					__( 'Back to %s', 'newspack-plugin' ),
					Group_Subscription::get_label_lower( 'plural' )
				),
			];
		}
		return null;
	}

	/**
	 * Print the current page's back link first in the content, above any alert, notice or title.
	 */
	public static function render_page_back_link(): void {
		$back_link = self::get_page_back_link();
		if ( empty( $back_link['url'] ) || empty( $back_link['label'] ) ) {
			return;
		}
		?>
		<a href="<?php echo \esc_url( $back_link['url'] ); ?>" class="newspack-ui__link newspack-my-account__back-link">
			<?php Newspack_UI_Icons::print_svg( 'chevronLeft' ); ?>
			<?php echo \esc_html( $back_link['label'] ); ?>
		</a>
		<?php
	}

	/**
	 * Check if the current page is a subscription page.
	 *
	 * @deprecated Use My_Account_UI_V1::is_current_menu_item(), which also places donations and orders.
	 *
	 * @param string $endpoint The current My Account page endpoint.
	 * @return bool Whether the current page is a subscription page.
	 */
	public static function is_subscription_page( $endpoint ) {
		if ( 'subscriptions' !== $endpoint ) {
			return false;
		}
		return function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'view-subscription' );
	}

	/**
	 * Remove required fields from the account settings form.
	 *
	 * @param array $required_fields The required fields.
	 * @return array The required fields.
	 */
	public static function account_settings_required_fields( $required_fields ) {
		unset( $required_fields['account_display_name'] );
		return $required_fields;
	}

	/**
	 * Subscription statuses that still bill the reader, or will once a failed
	 * payment is retried: active, set to cancel at the end of its term, or on hold.
	 *
	 * @return string[]
	 */
	private static function get_billing_subscription_statuses(): array {
		return array_merge( WooCommerce_Connection::ACTIVE_SUBSCRIPTION_STATUSES, [ 'on-hold' ] );
	}

	/**
	 * Whether the reader is the customer on a subscription that is active, set to
	 * cancel at the end of its term, or on hold, and that deleting their account
	 * cancels.
	 *
	 * A gift the reader bought is left out: deleting the buyer's account doesn't
	 * cancel it. A group member or a gift's recipient doesn't count either, because
	 * neither is billed for it.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool
	 */
	private static function pays_for_subscription( int $user_id ): bool {
		if ( ! function_exists( 'wcs_get_subscriptions' ) ) {
			return false;
		}
		$subscriptions = \wcs_get_subscriptions(
			[
				'customer_id'            => $user_id,
				'subscription_status'    => self::get_billing_subscription_statuses(),
				'subscriptions_per_page' => -1,
			]
		);
		foreach ( $subscriptions as $subscription ) {
			if ( ! ( class_exists( 'WCS_Gifting' ) && \WCS_Gifting::is_gifted_subscription( $subscription ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What deleting the account does, for the Delete account row: which recurring
	 * payments it cancels. Counts the subscriptions the reader is billed for, and
	 * leaves out gifts they bought, which deleting the account does not cancel.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string
	 */
	public static function get_delete_account_summary( int $user_id ): string {
		$subscriptions = 0;
		$donations     = 0;
		foreach ( My_Account_Donations::get_user_subscriptions( $user_id ) as $type => $items ) {
			foreach ( $items as $subscription ) {
				if (
					$user_id !== (int) $subscription->get_customer_id()
					|| ! $subscription->has_status( self::get_billing_subscription_statuses() )
					|| ( class_exists( 'WCS_Gifting' ) && \WCS_Gifting::is_gifted_subscription( $subscription ) )
				) {
					continue;
				}
				if ( 'donations' === $type ) {
					++$donations;
				} else {
					++$subscriptions;
				}
			}
		}

		if ( $subscriptions && $donations ) {
			return __( "Cancels your recurring payments and removes your profile and sign-in. You can't undo this.", 'newspack-plugin' );
		}
		if ( $subscriptions ) {
			return 1 === $subscriptions
				? __( "Cancels your subscription and removes your profile and sign-in. You can't undo this.", 'newspack-plugin' )
				: __( "Cancels your subscriptions and removes your profile and sign-in. You can't undo this.", 'newspack-plugin' );
		}
		if ( $donations ) {
			return 1 === $donations
				? __( "Cancels your recurring donation and removes your profile and sign-in. You can't undo this.", 'newspack-plugin' )
				: __( "Cancels your recurring donations and removes your profile and sign-in. You can't undo this.", 'newspack-plugin' );
		}
		return __( "Removes your profile and sign-in. You can't undo this.", 'newspack-plugin' );
	}

	/**
	 * Display the modal to request account deletion.
	 */
	public static function delete_account_modal() {
		$user = \wp_get_current_user();

		// Only if the user is logged in and a reader.
		if ( ! \is_user_logged_in() || ! Reader_Activation::is_user_reader( $user ) ) {
			return;
		}

		// Warn about what deleting cancels, from what the reader pays for rather than the
		// `active_subscriptions` item, which lists what they hold. A group member holds a
		// product but pays for none. A gift's buyer pays for it, but deleting their
		// account doesn't cancel the gift, so it doesn't count.
		$pays_for_subscription    = self::pays_for_subscription( $user->ID );
		$active_donations         = Reader_Data::get_bool( $user->ID, 'is_donor' );
		$newsletter_subscriptions = Reader_Data::get_data( $user->ID, 'newsletter_subscribed_lists' );
		if ( is_string( $newsletter_subscriptions ) ) {
			$newsletter_subscriptions = json_decode( $newsletter_subscriptions );
		}

		$has_alternatives = $pays_for_subscription || ! empty( $newsletter_subscriptions ) || $active_donations;

		ob_start();
		?>
		<p>
			<?php
			$delete_sentences = [ __( 'Deleting your account is permanent. All your data will be removed from our systems.', 'newspack-plugin' ) ];
			if ( ! empty( $newsletter_subscriptions ) ) {
				$delete_sentences[] = __( 'Your newsletter subscriptions will be canceled.', 'newspack-plugin' );
			}
			if ( $pays_for_subscription ) {
				$delete_sentences[] = __( 'Your recurring payments will be canceled.', 'newspack-plugin' );
			}
			echo esc_html( implode( ' ', $delete_sentences ) );
			?>
		</p>
		<p><?php esc_html_e( "We'll email you a link, and your account is deleted when you open it.", 'newspack-plugin' ); ?></p>
		<?php
		$alternative_rows = [];
		$has_recurring    = $pays_for_subscription || $active_donations;
		if ( $has_recurring && My_Account_Donations::user_has_subscriptions( $user->ID ) ) {
			$alternative_rows[] = [
				'title'       => __( 'Subscriptions', 'newspack-plugin' ),
				'description' => __( 'Cancel any subscriptions you no longer need.', 'newspack-plugin' ),
				'button'      => __( 'Manage subscriptions', 'newspack-plugin' ),
				'href'        => My_Account::get_endpoint_url( 'subscriptions' ),
			];
		}
		if (
			$has_recurring
			&& ! empty( My_Account_Donations::get_user_subscriptions( $user->ID )['donations'] )
			&& function_exists( 'wc_get_account_menu_items' )
			&& isset( \wc_get_account_menu_items()[ My_Account_Donations::get_host_endpoint() ] )
		) {
			$alternative_rows[] = [
				'title'       => __( 'Donations', 'newspack-plugin' ),
				'description' => __( 'View or cancel your recurring donations.', 'newspack-plugin' ),
				'button'      => __( 'Manage donations', 'newspack-plugin' ),
				'href'        => My_Account::get_endpoint_url( My_Account_Donations::get_host_endpoint() ),
			];
		}
		if ( ! empty( $newsletter_subscriptions ) ) {
			$alternative_rows[] = [
				'title'       => __( 'Newsletters', 'newspack-plugin' ),
				'description' => __( 'Choose which newsletters you get.', 'newspack-plugin' ),
				'button'      => __( 'Manage newsletters', 'newspack-plugin' ),
				'href'        => My_Account::get_endpoint_url( 'newsletters' ),
			];
		}
		if ( ! empty( $alternative_rows ) ) :
			?>
		<p class="newspack-ui__color-text-gray"><?php esc_html_e( 'Instead of deleting your account, you can:', 'newspack-plugin' ); ?></p>
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-2 newspack-ui__spacing-top--2">
			<hr>
			<?php foreach ( $alternative_rows as $row ) : ?>
				<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-0">
					<p class="newspack-ui__font--medium"><?php echo esc_html( $row['title'] ); ?></p>
					<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--vertical-below-mobile newspack-ui__stack--justify-between newspack-ui__stack--align-baseline newspack-ui__stack--gap-0">
						<p class="newspack-ui__helper-text newspack-ui__spacing-top--0 newspack-ui__spacing-right--3"><?php echo esc_html( $row['description'] ); ?></p>
						<a class="newspack-ui__link" href="<?php echo esc_url( $row['href'] ); ?>"><?php echo esc_html( $row['button'] ); ?></a>
					</div>
				</div>
				<hr>
			<?php endforeach; ?>
		</div>
			<?php
		endif;
		$content_send_email = ob_get_clean();

		Newspack_UI::generate_modal(
			[
				'id'      => 'delete-account',
				'title'   => __( 'Delete account', 'newspack-plugin' ),
				'content' => $content_send_email,
				'size'    => $has_alternatives ? 'medium' : 'small',
				'actions' => [
					'cancel'  => [
						'label'  => __( 'Cancel', 'newspack-plugin' ),
						'type'   => 'outline',
						'action' => 'close',
					],
					'confirm' => [
						'label' => __( 'Delete account', 'newspack-plugin' ),
						'type'  => [ 'destructive', 'outline' ],
						'fetch' => [
							'url'      => \rest_url( 'newspack/v1/delete-account' ),
							'method'   => 'POST',
							'nonce'    => \wp_create_nonce( 'wp_rest' ),
							'snackbar' => sprintf(
								// translators: %s is the reader's email address.
								__( 'Check %s for a link to delete your account.', 'newspack-plugin' ),
								$user->user_email
							),
							'body'     => [
								'user_id' => $user->ID,
							],
						],
					],
				],
			]
		);
	}

	/**
	 * Handle after delete account.
	 */
	public static function handle_after_delete_account() {
		\wp_safe_redirect(
			\add_query_arg(
				WooCommerce_My_Account::AFTER_ACCOUNT_DELETION_PARAM,
				1,
				\home_url()
			)
		);
		exit;
	}

	/**
	 * Show a notice after the account is deleted.
	 */
	public static function add_after_delete_account_notice() {
		$account_deleted = filter_input( INPUT_GET, WooCommerce_My_Account::AFTER_ACCOUNT_DELETION_PARAM, FILTER_VALIDATE_BOOLEAN );
		if ( $account_deleted ) {
			Newspack_UI::add_notice(
				__( 'Your account has been deleted.', 'newspack-plugin' ),
				[
					'id'       => 'after-delete-account',
					'autohide' => true,
				]
			);
		}
	}

	/**
	 * Replace WooCommerce Subscriptions' cancelled notice with US spelling after a
	 * reader cancels a subscription, and with donation wording for a donation.
	 *
	 * @param WC_Subscription $subscription The cancelled subscription.
	 */
	public static function use_cancelled_notice( $subscription ) {
		// phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- matches WooCommerce Subscriptions' own string.
		$original = \_x( 'Your subscription has been cancelled.', 'Notice displayed to user confirming their action.', 'woocommerce-subscriptions' );
		if ( $subscription && WooCommerce_Update_Payment_Notice::is_donation_subscription( $subscription ) ) {
			self::swap_notice_text( 'Your subscription has been cancelled.', $original, 'Your donation has been canceled.', __( 'Your donation has been canceled.', 'newspack-plugin' ) );
			return;
		}
		self::swap_notice_text( 'Your subscription has been cancelled.', $original, 'Your subscription has been canceled.', __( 'Your subscription has been canceled.', 'newspack-plugin' ) );
	}

	/**
	 * Replace WooCommerce Subscriptions' reactivated notice with donation wording
	 * after a reader keeps a donation.
	 *
	 * @param WC_Subscription $subscription The reactivated subscription.
	 */
	public static function use_donation_reactivated_notice( $subscription ) {
		// phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- matches WooCommerce Subscriptions' own string.
		$subscription_notice = \_x( 'Your subscription has been reactivated.', 'Notice displayed to user confirming their action.', 'woocommerce-subscriptions' );
		self::replace_donation_notice( $subscription, 'Your subscription has been reactivated.', $subscription_notice, 'Your donation will continue.', __( 'Your donation will continue.', 'newspack-plugin' ) );
	}

	/**
	 * Swap a queued WooCommerce Subscriptions success notice for donation wording.
	 *
	 * Does nothing when the reader sees WooCommerce Subscriptions' notice translated but the
	 * donation wording would stay in English.
	 *
	 * @param WC_Subscription $subscription     The subscription the notice is about.
	 * @param string          $original_msgid   The English source of the notice WooCommerce Subscriptions queued.
	 * @param string          $original         The notice text as WooCommerce Subscriptions queued it.
	 * @param string          $replacement_msgid The English source of the donation wording.
	 * @param string          $replacement      The donation wording, translated if a translation exists.
	 */
	private static function replace_donation_notice( $subscription, $original_msgid, $original, $replacement_msgid, $replacement ) {
		if ( ! $subscription || ! WooCommerce_Update_Payment_Notice::is_donation_subscription( $subscription ) ) {
			return;
		}
		self::swap_notice_text( $original_msgid, $original, $replacement_msgid, $replacement );
	}

	/**
	 * Swap a queued success notice's text for a replacement.
	 *
	 * Does nothing when the original notice is translated but the replacement would stay in English.
	 *
	 * @param string $original_msgid    The English source of the queued notice.
	 * @param string $original          The notice text as queued.
	 * @param string $replacement_msgid The English source of the replacement.
	 * @param string $replacement       The replacement, translated if a translation exists.
	 */
	private static function swap_notice_text( $original_msgid, $original, $replacement_msgid, $replacement ) {
		if ( $original_msgid !== $original && $replacement_msgid === $replacement ) {
			return;
		}
		$notices = \wc_get_notices();
		foreach ( $notices['success'] ?? [] as $index => $notice ) {
			$text = is_array( $notice ) ? ( $notice['notice'] ?? '' ) : $notice;
			if ( $original === $text ) {
				$notices['success'][ $index ] = is_array( $notice )
					? array_merge( $notice, [ 'notice' => $replacement ] )
					: $replacement;
			}
		}
		\wc_set_notices( $notices );
	}

	/**
	 * What cancelling a subscription does to access once it ends. A group's owner learns
	 * that everyone they share it with loses access with them.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @return string Unescaped text.
	 */
	public static function get_cancel_access_sentence( \WC_Subscription $subscription ): string {
		$user_id     = \get_current_user_id();
		$is_owner    = $user_id === (int) $subscription->get_user_id();
		$is_seatless = Group_Subscription::is_seatless_owner( $user_id, $subscription );
		$others      = $is_owner && Group_Subscription::is_group_subscription( $subscription ) ? count( Group_Subscription::get_all_members( $subscription ) ) - 1 : 0;
		if ( $others < 1 ) {
			return $is_seatless
				? __( 'After that, your subscription ends unless you renew.', 'newspack-plugin' )
				: __( 'After that, your access ends unless you renew.', 'newspack-plugin' );
		}
		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );
		if ( $is_seatless ) {
			return sprintf(
				/* translators: 1: number of people in the group, 2: group name */
				_n(
					'After that, the %1$s member of %2$s loses access unless you renew.',
					'After that, the %1$s members of %2$s lose access unless you renew.',
					$others,
					'newspack-plugin'
				),
				number_format_i18n( $others ),
				(string) $settings['name']
			);
		}
		return sprintf(
			/* translators: 1: number of other people in the group, 2: group name */
			_n(
				'After that, you and the %1$s other member of %2$s lose access unless you renew.',
				'After that, you and the %1$s other members of %2$s lose access unless you renew.',
				$others,
				'newspack-plugin'
			),
			number_format_i18n( $others ),
			(string) $settings['name']
		);
	}

	/**
	 * Confirmation modal to cancel a subscription.
	 * Rendered when viewing a single subscription page.
	 *
	 * @param WC_Subscription $subscription The subscription.
	 */
	public static function cancel_subscription_modal( $subscription ) {
		// Only if the user is logged in and a reader.
		if ( ! \is_user_logged_in() || ! Reader_Activation::is_user_reader( \wp_get_current_user() ) ) {
			return;
		}

		if ( ! $subscription || ! is_a( $subscription, 'WC_Subscription' ) ) {
			return;
		}
		$next_payment = $subscription->get_time( 'next_payment' );
		if (
			// See: wcs_get_all_user_actions_for_subscription().
			$subscription->can_be_updated_to( 'cancelled' ) && ! $subscription->is_one_payment() &&
			(
				( $subscription->has_status( 'on-hold' ) && empty( $next_payment ) ) ||
				$next_payment > 0
			)
		) {
			$next_payment_date = $next_payment && $subscription->has_status( 'active' ) ? My_Account_Donations::format_subscription_date( $subscription, 'next_payment' ) : null;
			$is_donation       = WooCommerce_Update_Payment_Notice::is_donation_subscription( $subscription );
			$last_donation     = $is_donation ? My_Account_Donations::format_timestamp( My_Account_Donations::get_last_payment_timestamp( $subscription, true ) ) : '';
			ob_start();
			if ( $is_donation ) :
				?>
			<p>
				<?php echo wp_kses( nl2br( esc_html( My_Account_Invoices::get_cancel_message() ) ), [ 'br' => [] ] ); ?>
			</p>
			<p>
				<?php
				if ( $next_payment_date ) {
					echo wp_kses_post(
						sprintf(
							// Translators: %s is the next payment date.
							__( 'We won\'t take any more payments, including the one due on %s.', 'newspack-plugin' ),
							'<strong>' . esc_html( $next_payment_date ) . '</strong>'
						)
					);
				} else {
					esc_html_e( 'If you cancel now, we won\'t take any more payments.', 'newspack-plugin' );
				}
				?>
			</p>
				<?php if ( $last_donation ) : ?>
			<p class="newspack-ui__color-text-gray">
					<?php
					echo esc_html(
						sprintf(
							// Translators: %s is the date of the donor's last payment.
							__( 'Your last donation was on %s.', 'newspack-plugin' ),
							$last_donation
						)
					);
					?>
			</p>
					<?php
			endif;
			else :
				?>
			<p>
				<?php
				if ( $next_payment_date ) {
					echo wp_kses_post(
						sprintf(
							// Translators: %s is the next payment date.
							__( 'If you cancel now, your subscription stays active until %s.', 'newspack-plugin' ),
							'<strong>' . esc_html( $next_payment_date ) . '</strong>'
						)
					);
				} else {
					esc_html_e( 'If you cancel now, your subscription stays active until the end of the current billing period.', 'newspack-plugin' );
				}
				?>
			</p>
			<p class="newspack-ui__color-text-gray">
				<?php echo esc_html( self::get_cancel_access_sentence( $subscription ) ); ?>
			</p>
				<?php
			endif;
			$content = ob_get_clean();
			Newspack_UI::generate_modal(
				[
					'id'      => 'confirm-subscription-cancellation',
					'title'   => $is_donation ? __( 'Cancel donation', 'newspack-plugin' ) : __( 'Cancel subscription', 'newspack-plugin' ),
					'content' => $content,
					'actions' => [
						'confirm' => [
							'label' => $is_donation ? __( 'Cancel donation', 'newspack-plugin' ) : __( 'Cancel subscription', 'newspack-plugin' ),
							'type'  => 'destructive',
							'url'   => \wcs_get_users_change_status_link( $subscription->get_id(), 'cancelled' ),
						],
						'cancel'  => [
							'label'  => $is_donation ? __( 'Keep donation', 'newspack-plugin' ) : __( 'Keep subscription', 'newspack-plugin' ),
							'type'   => 'outline',
							'action' => 'close',
						],
					],
				]
			);
		}
	}

	/**
	 * Set "Add Payment Method" endpoint to "payment-methods".
	 * The add-payment-method form is now rendered via a modal.
	 *
	 * @return string
	 */
	public static function add_payment_method_endpoint() {
		return \get_option( 'woocommerce_myaccount_payment_methods_endpoint', 'payment-methods' );
	}

	/**
	 * Redirect "Addresses" to the "Payment Information" page.
	 */
	public static function redirect_payment_information_endpoint() {
		if ( function_exists( 'is_account_page' ) && \is_account_page() ) {
			global $wp;
			$current_url = \trailingslashit( \home_url( $wp->request ) );
			if ( \trailingslashit( \wc_get_account_endpoint_url( 'edit-address' ) ) === $current_url ) {
				\wp_safe_redirect( \wc_get_account_endpoint_url( 'payment-methods' ) );
				exit;
			}
		}
	}

	/**
	 * Redirect the Orders endpoint to the My Account dashboard for any user with no orders to list there.
	 * Pairs with hiding the menu item in `my_account_menu_items()` so bookmarks / typed URLs
	 * don't dead-end on the empty state.
	 */
	public static function redirect_empty_orders_endpoint() {
		self::maybe_redirect_dead_end_endpoint( 'orders' );
	}

	/**
	 * Redirect the Payment Methods endpoint to the dashboard for group members with no orders.
	 */
	public static function redirect_empty_payment_methods_endpoint() {
		self::maybe_redirect_dead_end_endpoint( 'payment-methods' );
	}

	/**
	 * Shared redirect helper: bounce a dead-end My Account endpoint to the dashboard so a
	 * bookmark / typed URL matches the hidden nav item. The condition mirrors the per-endpoint
	 * nav-hiding in `my_account_menu_items()`: Orders is hidden for any user with no orders to list,
	 * Payment Information for a group member without orders or saved billing data.
	 *
	 * @param string $endpoint WooCommerce account endpoint slug.
	 */
	private static function maybe_redirect_dead_end_endpoint( $endpoint ) {
		if ( ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return;
		}
		global $wp;
		$current_url = \trailingslashit( \home_url( $wp->request ) );
		if ( \trailingslashit( \wc_get_account_endpoint_url( $endpoint ) ) !== $current_url ) {
			return;
		}
		$should_redirect = 'orders' === $endpoint
			? ! self::current_user_has_listed_orders()
			: self::should_suppress_payment_information();
		if ( ! $should_redirect ) {
			return;
		}
		\wp_safe_redirect( \wc_get_page_permalink( 'myaccount' ) );
		exit;
	}

	/**
	 * Whether to hide payment information for the current reader.
	 *
	 * @return bool True when the reader is a group member without their own orders or billing data.
	 */
	private static function should_suppress_payment_information() {
		if ( Memberships::is_active() ) {
			return false;
		}
		$user_id = \get_current_user_id();
		if ( ! $user_id || ! class_exists( __NAMESPACE__ . '\\Group_Subscription' ) ) {
			return false;
		}
		$group_subscription_ids = Group_Subscription::get_group_subscriptions_for_user( $user_id, true );
		if ( empty( $group_subscription_ids ) ) {
			return false;
		}
		if ( self::current_user_has_orders() ) {
			return false;
		}
		return ! self::current_user_has_saved_billing_data();
	}

	/**
	 * Whether the current reader has saved billing data (payment methods or billing/shipping address).
	 *
	 * @return bool
	 */
	private static function current_user_has_saved_billing_data() {
		static $cache = [];
		$user_id = \get_current_user_id();
		if ( isset( $cache[ $user_id ] ) ) {
			return $cache[ $user_id ];
		}
		if ( ! $user_id ) {
			$cache[ $user_id ] = false;
			return $cache[ $user_id ];
		}
		if ( function_exists( 'wc_get_customer_saved_methods_list' ) && ! empty( \wc_get_customer_saved_methods_list( $user_id ) ) ) {
			$cache[ $user_id ] = true;
			return $cache[ $user_id ];
		}
		foreach ( [ 'billing_address_1', 'shipping_address_1' ] as $meta_key ) {
			if ( \get_user_meta( $user_id, $meta_key, true ) ) {
				$cache[ $user_id ] = true;
				return $cache[ $user_id ];
			}
		}
		$cache[ $user_id ] = false;
		return $cache[ $user_id ];
	}

	/**
	 * Whether the Orders page has anything to list for the current user: an order that is
	 * neither a donation nor a payment for a subscription.
	 *
	 * @return bool
	 */
	private static function current_user_has_listed_orders() {
		return My_Account_Donations::user_has_listed_orders( \get_current_user_id() );
	}

	/**
	 * Whether the current user has any orders. Per-request memoized.
	 *
	 * @return bool
	 */
	private static function current_user_has_orders() {
		static $cache = [];
		$user_id = \get_current_user_id();
		if ( isset( $cache[ $user_id ] ) ) {
			return $cache[ $user_id ];
		}
		if ( ! $user_id || ! function_exists( 'wc_get_orders' ) ) {
			$cache[ $user_id ] = false;
			return $cache[ $user_id ];
		}
		$cache[ $user_id ] = (bool) \wc_get_orders(
			[
				'customer_id' => $user_id,
				'limit'       => 1,
				'return'      => 'ids',
				'status'      => 'any',
			]
		);
		return $cache[ $user_id ];
	}

	/**
	 * Render confirmation modals for deleting saved payment methods.
	 *
	 * @param bool $has_methods Whether there are saved payment methods to render.
	 */
	public static function delete_payment_method_modals( $has_methods ) {
		if ( ! $has_methods ) {
			return;
		}

		$saved_methods = \wc_get_customer_saved_methods_list( \get_current_user_id() );

		if ( empty( $saved_methods ) || ! is_array( $saved_methods ) ) {
			return;
		}

		foreach ( $saved_methods as $methods ) {
			foreach ( $methods as $method ) {
				$delete_url = $method['actions']['delete']['url'] ?? '';

				if ( empty( $delete_url ) ) {
					continue;
				}

				$modal_suffix = \sanitize_html_class( md5( $delete_url ) );
				$brand        = ! empty( $method['method']['brand'] ) ? \wc_get_credit_card_type_label( $method['method']['brand'] ) : '';
				$last4        = $method['method']['last4'] ?? '';
				$expires      = $method['expires'] ?? '';

				// Parse the URL to extract query parameters.
				$parsed_url   = \wp_parse_url( $delete_url );
				$query_params = [];

				if ( ! empty( $parsed_url['query'] ) ) {
					\parse_str( $parsed_url['query'], $query_params );
				}

				// Reconstruct the base URL without query parameters.
				$form_action_base = \remove_query_arg( array_keys( $query_params ), $delete_url );

				ob_start();
				?>
				<p><?php \esc_html_e( 'Are you sure you want to delete this payment method from your account?', 'newspack-plugin' ); ?></p>
				<div class="payment-method-preview newspack-ui__font--s newspack-ui__font--bold">
					<?php
					$lines = [];

					if ( $brand ) {
						$lines[] = $brand;
					}

					if ( $last4 ) {
						$lines[] = sprintf(
							/* translators: last 4 digits. */
							__( 'Ending in %s', 'newspack-plugin' ),
							$last4
						);
					}

					if ( $expires ) {
						$lines[] = sprintf(
							/* translators: expiration date. */
							__( 'Exp. %s', 'newspack-plugin' ),
							$expires
						);
					}

					if ( ! empty( $lines ) ) {
						echo implode( '<br>', array_map( 'esc_html', $lines ) );
					}
					?>
				</div>
				<?php
				// Add query parameters as hidden form fields.
				foreach ( $query_params as $param_name => $param_value ) {
					printf(
						'<input type="hidden" name="%1$s" value="%2$s">',
						\esc_attr( $param_name ),
						\esc_attr( $param_value )
					);
				}

				$content = ob_get_clean();

				Newspack_UI::generate_modal(
					[
						'id'          => 'delete-payment-method-' . $modal_suffix,
						'title'       => __( 'Delete payment method', 'newspack-plugin' ),
						'content'     => $content,
						'size'        => 'small',
						'form'        => 'GET',
						'form_action' => $form_action_base,
						'form_id'     => 'delete_payment_method_' . $modal_suffix,
						'actions'     => [
							'delete' => [
								'label' => __( 'Delete payment method', 'newspack-plugin' ),
								'type'  => 'destructive',
							],
							'cancel' => [
								'label'  => __( 'Cancel', 'newspack-plugin' ),
								'type'   => 'outline',
								'action' => 'close',
							],
						],
					]
				);
			}
		}
	}

	/**
	 * Render the "Add Payment Method" modal.
	 */
	public static function add_payment_method_modal() {
		if ( ! \is_user_logged_in() || ! Reader_Activation::is_user_reader( \wp_get_current_user() ) ) {
			return;
		}
		// Set the query var so payment gateways can detect the add-payment-method context.
		global $wp;
		$wp->query_vars['add-payment-method'] = true;
		ob_start();
		\woocommerce_account_add_payment_method();
		$content = ob_get_clean();
		Newspack_UI::generate_modal(
			[
				'id'              => 'add-payment-method',
				'title'           => __( 'Add payment method', 'newspack-plugin' ),
				'content'         => $content,
				'content_is_safe' => true, // Allow the contents of `woocommerce_account_add_payment_method` to be rendered as is.
				'size'            => 'small',
				'form'            => 'POST',
				'form_class'      => 'newspack-ui__accordion newspack-ui__accordion--open',
				'form_id'         => 'add_payment_method',
			]
		);
	}

	/**
	 * Render the "Add Address" modal.
	 */
	public static function add_address_modals() {
		if ( ! \is_user_logged_in() || ! Reader_Activation::is_user_reader( \wp_get_current_user() ) ) {
			return;
		}
		$address_types = [ 'billing' => __( 'Billing', 'newspack-plugin' ) ];
		if ( ! \wc_ship_to_billing_address_only() && \wc_shipping_enabled() ) {
			$address_types['shipping'] = __( 'Shipping', 'newspack-plugin' );
		}
		$address_types = \apply_filters( 'woocommerce_my_account_get_addresses', $address_types );
		foreach ( $address_types as $address_type => $address_name ) {
			$address = \wc_get_account_formatted_address( $address_type );

			ob_start();
			\woocommerce_account_edit_address( $address_type );
			$content = ob_get_clean();

			$edit_address_url = \add_query_arg(
				'edit-address',
				$address_type,
				\wc_get_endpoint_url( 'edit-address', $address_type )
			);

			Newspack_UI::generate_modal(
				[
					'id'              => 'edit-address-' . $address_type,
					'title'           => ! empty( $address ) ? sprintf(
						// Translators: %s is the address type.
						__( 'Edit %s address', 'newspack-plugin' ),
						$address_type
					) : sprintf(
						// Translators: %s is the address type.
						__( 'Add %s address', 'newspack-plugin' ),
						$address_type
					),
					'content'         => $content,
					'content_is_safe' => true, // Allow the contents of `woocommerce_account_edit_address` to be rendered as is.
					'size'            => 'medium',
					'form'            => 'POST',
					'form_id'         => 'edit_address_' . $address_type,
					'form_action'     => $edit_address_url,
				]
			);
		}
	}

	/**
	 * Render the "Delete Address" confirmation modals.
	 */
	public static function delete_address_modals() {
		if ( ! \is_user_logged_in() || ! Reader_Activation::is_user_reader( \wp_get_current_user() ) ) {
			return;
		}

		$address_types = [ 'billing' => __( 'Billing', 'newspack-plugin' ) ];
		if ( ! \wc_ship_to_billing_address_only() && \wc_shipping_enabled() ) {
			$address_types['shipping'] = __( 'Shipping', 'newspack-plugin' );
		}
		$address_types = \apply_filters( 'woocommerce_my_account_get_addresses', $address_types );

		foreach ( $address_types as $address_type => $address_name ) {
			$address = \wc_get_account_formatted_address( $address_type );

			// Only create delete modal if address exists.
			if ( ! empty( $address ) ) {
				ob_start();
				?>
				<p>
					<?php esc_html_e( 'Are you sure you want to delete this address from your account?', 'newspack-plugin' ); ?>
				</p>
				<div class="address-preview newspack-ui__font--bold">
					<?php echo wp_kses_post( $address ); ?>
				</div>

				<?php
				// Create hidden form fields to clear the address.
					$fields = [
						$address_type . '_first_name' => '',
						$address_type . '_last_name'  => '',
						$address_type . '_company'    => '',
						$address_type . '_address_1'  => '',
						$address_type . '_address_2'  => '',
						$address_type . '_city'       => '',
						$address_type . '_postcode'   => '',
						$address_type . '_country'    => '',
						$address_type . '_state'      => '',
						'save_address'                => 'Save address',
						'action'                      => 'edit_address',
						'newspack_delete_address'     => $address_type,
					];

					// Add email and phone for billing addresses.
					if ( 'billing' === $address_type ) {
						$fields['billing_email'] = '';
						$fields['billing_phone'] = '';
					}

					foreach ( $fields as $field_name => $field_value ) {
						echo '<input type="hidden" name="' . esc_attr( $field_name ) . '" value="' . esc_attr( $field_value ) . '">';
					}
					$request_uri = filter_input( INPUT_SERVER, 'REQUEST_URI', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) ?? '';
					?>
					<input type="hidden" id="woocommerce-delete-address-nonce-<?php echo esc_attr( $address_type ); ?>" name="woocommerce-edit-address-nonce" value="<?php echo esc_attr( \wp_create_nonce( 'woocommerce-edit_address' ) ); ?>">
					<input type="hidden" name="_wp_http_referer" value="<?php echo esc_attr( \wp_unslash( $request_uri ) ); ?>">
					<?php
					$content            = ob_get_clean();
					$delete_address_url = \add_query_arg(
						'edit-address',
						$address_type,
						\wc_get_endpoint_url( 'edit-address', $address_type )
					);

					Newspack_UI::generate_modal(
						[
							'id'          => 'delete-address-' . $address_type,
							'title'       => sprintf(
								// Translators: %s is the address type.
								__( 'Delete %s address', 'newspack-plugin' ),
								$address_type
							),
							'content'     => $content,
							'size'        => 'small',
							'form'        => 'POST',
							'form_action' => $delete_address_url,
							'form_id'     => 'delete_address_' . $address_type,
							'actions'     => [
								'delete' => [
									'label' => __( 'Delete address', 'newspack-plugin' ),
									'type'  => 'destructive',
								],
								'cancel' => [
									'label'  => __( 'Cancel', 'newspack-plugin' ),
									'type'   => 'outline',
									'action' => 'close',
								],
							],
						]
					);
			}
		}
	}

	/**
	 * Handle delete address submission.
	 *
	 * @param int    $user_id      User ID being saved.
	 * @param string $address_type Type of address; 'billing' or 'shipping'.
	 */
	public static function handle_delete_address_submission( $user_id, $address_type ) {
		$delete_request = filter_input( INPUT_POST, 'newspack_delete_address', FILTER_SANITIZE_FULL_SPECIAL_CHARS );

		if ( empty( $delete_request ) || $delete_request !== $address_type ) {
			return;
		}

		$notices = \wc_get_notices();

		if ( empty( $notices ) || empty( $notices['error'] ) ) {
			return;
		}

		unset( $notices['error'] );
		\wc_set_notices( $notices );
	}

	/**
	 * Reorder address fields.
	 *
	 * @param array  $address The address.
	 * @param string $load_address The address type (billing or shipping).
	 * @return array The address.
	 */
	public static function reorder_address_fields( $address, $load_address ) {
		// Move state before postcode.
		if ( isset( $address[ $load_address . '_state' ] ) ) {
			$address[ $load_address . '_state' ]['priority'] = 80;
		}

		if ( isset( $address[ $load_address . '_postcode' ] ) ) {
			$address[ $load_address . '_postcode' ]['priority'] = 90;
		}

		// Move email before phone by setting its priority to phone's priority minus 1.
		if ( isset( $address[ $load_address . '_phone' ] ) && isset( $address[ $load_address . '_email' ] ) ) {
			$address[ $load_address . '_email' ]['priority'] = $address[ $load_address . '_phone' ]['priority'] - 1;
		}

		return $address;
	}

	/**
	 * Render the content around the [woocommerce_my_account] shortcode inside the
	 * woocommerce-MyAccount-content context.
	 *
	 * This is necessary because of the highly customized grid layout.
	 */
	public static function render_content_around_shortcode() {
		// Custom content goes on the page readers land on: the Overview, or Account settings when the root redirects there.
		global $wp;
		$lands_here = My_Account_Overview::is_root();
		if ( ! $lands_here && ! My_Account_Overview::is_shown_to_current_reader() ) {
			$lands_here = isset( $wp->query_vars['edit-account'] );
		}
		if ( ! $lands_here ) {
			return;
		}

		$content = get_the_content();
		if ( empty( $content ) ) {
			return;
		}
		$parts = explode( '[woocommerce_my_account]', $content );

		$before = ! empty( $parts[0] ) ? $parts[0] : '';
		if ( ! empty( $before ) ) {
			add_action(
				'woocommerce_account_content',
				function() use ( $before ) {
					echo apply_filters( 'the_content', $before ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				},
				9 // Right before the shortcode.
			);
		}

		$after = ! empty( $parts[1] ) ? $parts[1] : '';
		if ( ! empty( $after ) ) {
			add_action(
				'woocommerce_account_content',
				function() use ( $after ) {
					echo apply_filters( 'the_content', $after ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				},
				11 // Right after the shortcode.
			);
		}
	}

	/**
	 * Render subscription actions as a dropdown menu.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 */
	public static function render_subscription_header( $subscription ) {
		if ( ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return;
		}
		$args = [
			'actions'      => \wcs_get_all_user_actions_for_subscription( $subscription, \get_current_user_id() ),
			'subscription' => $subscription,
		];
		\load_template( __DIR__ . '/templates/v1/subscription-header.php', true, $args );
	}

	/**
	 * Format the payment method for the subscription details table.
	 *
	 * @param string           $payment_method The payment method.
	 * @param \WC_Subscription $subscription The subscription.
	 *
	 * @return string The formatted payment method.
	 */
	public static function formatted_payment_method( $payment_method, $subscription ) {
		// Strip "via" from the payment method (case-insensitive).
		$payment_method = str_ireplace( 'via ', '', $payment_method );
		return $payment_method;
	}

	/**
	 * The current page's title, and whether it repeats the current navigation item.
	 *
	 * @return array{title: string, matches_nav: bool}|null The title and whether it matches the navigation, or null when the page renders its own.
	 */
	public static function get_page_title(): ?array {
		if ( ! function_exists( 'WC' ) || ! function_exists( 'wc_get_account_menu_items' ) ) {
			return null;
		}
		$endpoint = \WC()->query->get_current_endpoint();
		// The subscription and group pages title themselves, with the product or group name.
		if ( in_array( $endpoint, [ 'view-subscription', Group_Subscription_MyAccount::GROUP_ENDPOINT ], true ) ) {
			return null;
		}
		$menu_items = \wc_get_account_menu_items();
		if ( $endpoint && isset( $menu_items[ $endpoint ] ) ) {
			return [
				'title'       => $menu_items[ $endpoint ],
				'matches_nav' => true,
			];
		}
		// Payment methods and addresses share this page, which the menu calls "Payment information".
		if ( 'payment-methods' === $endpoint ) {
			return [
				'title'       => __( 'Payment information', 'newspack-plugin' ),
				'matches_nav' => false,
			];
		}
		if ( $endpoint ) {
			$title = \WC()->query->get_endpoint_title( $endpoint );
			return $title ? [
				'title'       => $title,
				'matches_nav' => false,
			] : null;
		}
		foreach ( $menu_items as $menu_endpoint => $label ) {
			if ( \wc_is_current_account_menu_item( $menu_endpoint ) ) {
				return [
					'title'       => $label,
					'matches_nav' => true,
				];
			}
		}
		return null;
	}

	/**
	 * Render the page title at the top of the account content.
	 */
	public static function render_page_title(): void {
		if ( self::render_order_header() ) {
			return;
		}
		$page_title = self::get_page_title();
		if ( empty( $page_title ) ) {
			return;
		}
		$classes = [ 'newspack-my-account__page-title', 'newspack-ui__font--l' ];
		if ( $page_title['matches_nav'] ) {
			$classes[] = 'newspack-my-account__page-title--matches-nav';
		}
		printf( '<h1 class="%s">%s</h1>', esc_attr( implode( ' ', $classes ) ), wp_kses_post( $page_title['title'] ) );
	}

	/**
	 * Drop the Related subscriptions table WooCommerce Subscriptions prints under order
	 * details. Subscription and donation payments live on their own pages here, so an
	 * order listed against a subscription only adds noise on the order and thank-you pages.
	 */
	public static function remove_related_subscriptions(): void {
		\remove_action( 'woocommerce_order_details_after_order_table', 'WC_Subscriptions_Order::add_subscriptions_to_view_order_templates' );
	}

	/**
	 * Render the order page header: the title, the order's status and its actions.
	 *
	 * @return bool Whether the header was rendered.
	 */
	private static function render_order_header(): bool {
		if ( 'view-order' !== \WC()->query->get_current_endpoint() ) {
			return false;
		}
		$order_id = \absint( \get_query_var( 'view-order' ) );
		$order    = $order_id ? \wc_get_order( $order_id ) : false;
		if ( ! $order || ! \current_user_can( 'view_order', $order_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's meta capability, checked the same way by the view-order endpoint.
			return false;
		}
		\remove_action( 'woocommerce_order_details_after_order_table', 'woocommerce_order_again_button' );
		\load_template(
			__DIR__ . '/templates/v1/order-header.php',
			false,
			[
				'order'   => $order,
				'actions' => self::get_order_actions( $order ),
			]
		);
		return true;
	}

	/**
	 * The status modifier for an order or subscription status: success for settled
	 * states, warning for failed and pending-payment ones, error for cancelled,
	 * expired and refunded ones, neutral for the rest.
	 *
	 * @param string $status Order or subscription status, without the `wc-` prefix.
	 * @return string The `newspack-ui__status` modifier, or an empty string for neutral.
	 */
	public static function get_status_modifier( string $status ): string {
		$status = str_replace( 'wc-', '', $status );
		if ( in_array( $status, [ 'active', 'completed' ], true ) ) {
			return 'success';
		}
		if ( in_array( $status, [ 'failed', 'pending' ], true ) ) {
			return 'warning';
		}
		if ( in_array( $status, [ 'cancelled', 'expired', 'refunded' ], true ) ) {
			return 'error';
		}
		return '';
	}

	/**
	 * The icon that marks an order or subscription status: a tick for settled
	 * states, a crossed circle for ended ones, the warning notice's triangle for
	 * a failed payment, and a clock or part-filled circle for states still in
	 * progress. A refund takes the settled tick, in the error color its modifier
	 * gives it.
	 *
	 * @param string $status Order or subscription status, without the `wc-` prefix.
	 * @return string A `Newspack_UI_Icons` icon name.
	 */
	public static function get_status_icon( string $status ): string {
		$status = str_replace( 'wc-', '', $status );
		$icons  = [
			'active'         => 'published',
			'completed'      => 'published',
			'cancelled'      => 'notAllowed',
			'expired'        => 'notAllowed',
			'ended'          => 'notAllowed',
			'failed'         => Newspack_UI::get_notice_icons()['warning'],
			'pending-cancel' => 'scheduled',
			'refunded'       => 'published',
		];
		return $icons[ $status ] ?? 'pending';
	}

	/**
	 * Render a status as an icon and its label. The icon is decorative; the label carries the status.
	 *
	 * @param string $status Order or subscription status.
	 * @param string $label  Label to show.
	 */
	public static function render_status( string $status, string $label ): void {
		self::print_status( self::get_status_modifier( $status ), self::get_status_icon( $status ), $label );
	}

	/**
	 * Render an in-progress status with no severity: the pending icon and a label.
	 *
	 * @param string $label Label to show.
	 */
	public static function render_neutral_status( string $label ): void {
		self::print_status( '', 'pending', $label );
	}

	/**
	 * A box with text on one side and an action on the other.
	 *
	 * @param string $title  Title, if any.
	 * @param string $text   Text.
	 * @param string $action Markup of the action, escaped.
	 */
	public static function render_callout( string $title, string $text, string $action ): void {
		?>
		<div class="newspack-ui__box newspack-my-account__callout">
			<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--vertical-below-mobile newspack-ui__stack--gap-4 newspack-ui__stack--align-center newspack-ui__stack--justify-between">
				<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1">
					<?php if ( $title ) : ?>
						<strong class="newspack-ui__font--bold"><?php echo esc_html( $title ); ?></strong>
					<?php endif; ?>
					<p class="newspack-ui__spacing-top--0 newspack-ui__spacing-bottom--0"><?php echo esc_html( $text ); ?></p>
				</div>
				<?php echo $action; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the callers. ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Markup of a button that opens a My Account dialog, the one with the ID
	 * `newspack-my-account__{$modal_id}`.
	 *
	 * @param string $label    Label.
	 * @param string $variant  Button variant.
	 * @param string $modal_id ID of the dialog, without its `newspack-my-account__` prefix.
	 * @return string
	 */
	public static function get_modal_button( string $label, string $variant, string $modal_id ): string {
		return '<button type="button" class="newspack-ui__button newspack-ui__button--' . esc_attr( $variant ) . ' newspack-ui__button--small newspack-ui__button--medium-on-mobile" aria-haspopup="dialog" data-newspack-my-account-modal="' . esc_attr( $modal_id ) . '">' . esc_html( $label ) . '</button>';
	}

	/**
	 * Print a status: its decorative icon, then its label.
	 *
	 * @param string $modifier The `newspack-ui__status` modifier, or an empty string for neutral.
	 * @param string $icon     A `Newspack_UI_Icons` icon name.
	 * @param string $label    Label to show.
	 */
	public static function print_status( string $modifier, string $icon, string $label ): void {
		?>
		<span class="newspack-ui__status<?php echo $modifier ? ' newspack-ui__status--' . esc_attr( $modifier ) : ''; ?>"><?php Newspack_UI_Icons::print_svg( $icon ); ?><?php echo esc_html( $label ); ?></span>
		<?php
	}

	/**
	 * Render the state of a subscription, donation or access as a badge.
	 *
	 * @param string $status Status, as `get_status_modifier()` takes it.
	 * @param string $label  Label to show.
	 */
	public static function render_state_badge( string $status, string $label ): void {
		self::print_badge( self::get_status_modifier( $status ), $label );
	}

	/**
	 * Print a badge.
	 *
	 * @param string $modifier The `newspack-ui__badge` modifier, or an empty string for neutral.
	 * @param string $label    Label to show.
	 */
	private static function print_badge( string $modifier, string $label ): void {
		?>
		<span class="newspack-ui__badge newspack-ui__badge--<?php echo esc_attr( $modifier ? $modifier : 'secondary' ); ?>"><?php echo esc_html( $label ); ?></span>
		<?php
	}

	/**
	 * Whether a subscription is on hold because a renewal payment failed: its latest
	 * renewal order is failed or pending payment, and the reader can pay it, so the
	 * label agrees with the "Pay now" link on that order's Billing history row.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @return bool
	 */
	public static function subscription_payment_failed( $subscription ): bool {
		if ( ! $subscription->has_status( 'on-hold' ) ) {
			return false;
		}
		$last_renewal = $subscription->get_last_order( 'all', [ 'renewal' ] );
		return is_a( $last_renewal, 'WC_Order' )
			&& $last_renewal->has_status( [ 'failed', 'pending' ] )
			&& self::order_can_be_paid( $last_renewal );
	}

	/**
	 * The card the current reader's subscription will charge next, when it expires
	 * before that payment. Only the customer can change the card, so readers who
	 * don't pay for the subscription, such as group members and gift recipients,
	 * never get one.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @return \WC_Payment_Token_CC|null
	 */
	public static function get_card_to_update( $subscription ) {
		if ( ! class_exists( __NAMESPACE__ . '\Card_Expiry_Warning' ) || ! $subscription instanceof \WC_Subscription ) {
			return null;
		}
		$user_id = \get_current_user_id();
		if ( (int) $subscription->get_customer_id() !== $user_id || My_Account_Subscriptions::hides_billing( $subscription, $user_id ) ) {
			return null;
		}
		return Card_Expiry_Warning::get_card_expiring_before_renewal( $subscription );
	}

	/**
	 * The status modifier for a subscription: on hold reads as a warning, since
	 * the reader has lost access until it is resolved.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @return string The `newspack-ui__status` modifier, or an empty string for neutral.
	 */
	public static function get_subscription_status_modifier( $subscription ): string {
		return $subscription->has_status( 'on-hold' ) ? 'warning' : self::get_status_modifier( $subscription->get_status() );
	}

	/**
	 * The status label for a subscription, naming an unpaid renewal as such: failed when a
	 * charge was declined, due when none was tried, as the payment notice words it. Canceled
	 * statuses use US spelling and sentence case instead of WooCommerce's "Cancelled" and
	 * "Pending Cancellation".
	 *
	 * @param \WC_Subscription $subscription   The subscription.
	 * @param bool|null        $payment_failed Whether its renewal payment failed, when the caller already knows.
	 * @return string
	 */
	public static function get_subscription_status_label( $subscription, ?bool $payment_failed = null ): string {
		if ( $payment_failed ?? self::subscription_payment_failed( $subscription ) ) {
			$last_renewal = $subscription->get_last_order( 'all', [ 'renewal' ] );
			if ( is_a( $last_renewal, 'WC_Order' ) && ! My_Account_Subscriptions::was_charge_attempted( $last_renewal ) ) {
				return __( 'Payment due', 'newspack-plugin' );
			}
			return __( 'Payment failed', 'newspack-plugin' );
		}
		$status = $subscription->get_status();
		$label  = \wcs_get_subscription_status_name( $status );
		if ( 'pending-cancel' === $status && 'Pending Cancellation' === $label ) {
			return \_x( 'Pending cancellation', 'Subscription status', 'newspack-plugin' );
		}
		if ( 'cancelled' === $status && 'Cancelled' === $label ) {
			return \_x( 'Canceled', 'Subscription status', 'newspack-plugin' );
		}
		return $label;
	}

	/**
	 * Render a subscription's state as a badge.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 */
	public static function render_subscription_status( $subscription ): void {
		self::print_badge( self::get_subscription_status_modifier( $subscription ), self::get_subscription_status_label( $subscription ) );
	}

	/**
	 * Render a subscription's state as an icon and its label, for a table cell. It has the
	 * label and severity of the card's badge.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 */
	public static function render_subscription_status_inline( $subscription ): void {
		$payment_failed = self::subscription_payment_failed( $subscription );
		$icon_status    = $payment_failed ? 'failed' : $subscription->get_status();
		self::print_status( self::get_subscription_status_modifier( $subscription ), self::get_status_icon( $icon_status ), self::get_subscription_status_label( $subscription, $payment_failed ) );
	}

	/**
	 * The status label for an order: a completed order reads as paid. A canceled order uses US
	 * spelling instead of WooCommerce's "Cancelled".
	 *
	 * @param \WC_Order $order The order.
	 * @return string
	 */
	public static function get_order_status_label( $order ): string {
		$status = $order->get_status();
		if ( 'completed' === $status ) {
			return __( 'Paid', 'newspack-plugin' );
		}
		$label = \wc_get_order_status_name( $status );
		if ( 'cancelled' === $status && 'Cancelled' === $label ) {
			return \_x( 'Canceled', 'Order status', 'newspack-plugin' );
		}
		return $label;
	}

	/**
	 * How the order header names a subscription, led by "your": a donation by how
	 * often it renews, anything else by its product.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @return string
	 */
	public static function get_subscription_reference( $subscription ): string {
		if ( WooCommerce_Update_Payment_Notice::is_donation_subscription( $subscription ) ) {
			$period = My_Account_Donations::get_single_period( $subscription );
			switch ( $period ) {
				case 'day':
					return __( 'your daily donation', 'newspack-plugin' );
				case 'week':
					return __( 'your weekly donation', 'newspack-plugin' );
				case 'month':
					return __( 'your monthly donation', 'newspack-plugin' );
				case 'year':
					return __( 'your yearly donation', 'newspack-plugin' );
				default:
					return __( 'your recurring donation', 'newspack-plugin' );
			}
		}
		$items   = array_values( $subscription->get_items() );
		$product = empty( $items ) ? null : $items[0]->get_product();
		if ( $product ) {
			/* translators: %s: the subscription's product name, such as "Digital Subscription". */
			return sprintf( __( 'your %s', 'newspack-plugin' ), $product->get_name() );
		}
		return __( 'your subscription', 'newspack-plugin' );
	}

	/**
	 * The lines the order header adds under the order date, one per subscription the
	 * order pays for: what the payment was for, linking to that subscription's page.
	 *
	 * @param \WC_Order $order The order.
	 * @return string[] Each line's markup, escaped.
	 */
	public static function get_order_subscription_lines( $order ): array {
		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return [];
		}
		$is_renewal = function_exists( 'wcs_order_contains_renewal' ) && \wcs_order_contains_renewal( $order );
		$lines      = [];
		foreach ( \wcs_get_subscriptions_for_order( $order, [ 'order_type' => [ 'parent', 'renewal', 'switch' ] ] ) as $subscription ) {
			if ( (int) $subscription->get_parent_id() === (int) $order->get_id() ) {
				/* translators: %s: a link to the subscription, such as "your monthly donation" or "your Premium Subscription". */
				$format = __( 'First payment for %s', 'newspack-plugin' );
			} elseif ( $is_renewal ) {
				/* translators: %s: a link to the subscription, such as "your monthly donation" or "your Premium Subscription". */
				$format = __( 'Renewal for %s', 'newspack-plugin' );
			} else {
				/* translators: %s: a link to the subscription, such as "your monthly donation" or "your Premium Subscription". */
				$format = __( 'Payment for %s', 'newspack-plugin' );
			}
			$link    = sprintf(
				'<a class="newspack-ui__link" href="%1$s">%2$s</a>',
				\esc_url( $subscription->get_view_order_url() ),
				\esc_html( self::get_subscription_reference( $subscription ) )
			);
			$lines[] = sprintf( \esc_html( $format ), $link );
		}
		return $lines;
	}

	/**
	 * Whether the reader can pay for an order from My Account: WooCommerce's own
	 * Pay condition, after plugins have filtered the order actions.
	 *
	 * @param \WC_Order $order The order.
	 * @return bool
	 */
	public static function order_can_be_paid( $order ): bool {
		return isset( \wc_get_account_orders_actions( $order )['pay'] );
	}

	/**
	 * Render an order's status and, when the order can be paid, a "Pay now" link after it.
	 *
	 * @param \WC_Order $order   The order.
	 * @param string    $label   Status label to show.
	 * @param bool      $can_pay Whether to add the "Pay now" link.
	 */
	public static function render_order_status( $order, string $label, bool $can_pay ): void {
		self::render_status( $order->get_status(), $label );
		if ( $can_pay ) {
			self::render_order_pay_link( $order );
		}
	}

	/**
	 * Render the "Pay now" link that follows an order's status.
	 *
	 * @param \WC_Order $order The order.
	 */
	public static function render_order_pay_link( $order ): void {
		$amount = html_entity_decode( \wp_strip_all_tags( \wc_price( $order->get_total(), [ 'currency' => $order->get_currency() ] ) ), ENT_QUOTES, 'UTF-8' );
		?>
		<span class="newspack-my-account__order-pay"><span aria-hidden="true">&middot;</span> <a class="newspack-ui__link pay" href="<?php echo \esc_url( $order->get_checkout_payment_url() ); ?>" aria-label="<?php /* translators: 1: the amount due, 2: the order number. */ echo \esc_attr( sprintf( __( 'Pay now, %1$s for order #%2$s', 'newspack-plugin' ), $amount, $order->get_order_number() ) ); ?>"><?php \esc_html_e( 'Pay now', 'newspack-plugin' ); ?></a></span>
		<?php
	}

	/**
	 * Render the status column of the Orders table.
	 *
	 * @param \WC_Order $order The order.
	 */
	public static function render_order_status_column( $order ): void {
		self::render_payment_status( $order, self::order_can_be_paid( $order ) );
	}

	/**
	 * Render the status of an order's payment row in a billing history. A refund is a row
	 * of its own, so a refunded order's payment still reads as paid.
	 *
	 * @param \WC_Order $order   The order.
	 * @param bool      $can_pay Whether to add the "Pay now" link.
	 */
	public static function render_payment_status( $order, bool $can_pay ): void {
		if ( $order->has_status( 'refunded' ) ) {
			self::render_status( 'completed', __( 'Paid', 'newspack-plugin' ) );
			return;
		}
		self::render_order_status( $order, self::get_order_status_label( $order ), $can_pay );
	}

	/**
	 * Render the amount of an order's payment row in a billing history: what was paid,
	 * whatever was refunded since.
	 *
	 * @param \WC_Order $order The order.
	 */
	public static function render_payment_amount( $order ): void {
		echo \wp_kses_post( $order->get_formatted_order_total( '', false ) );
	}

	/**
	 * The rows a billing history lists for its orders: each order's payment, each refund
	 * recorded on it, and the refund still owed on a canceled gift that couldn't be
	 * refunded automatically. Rows are newest first within the items given, so a paged
	 * list orders each page on its own; anything that isn't an order, such as a
	 * subscription, is listed as one row.
	 *
	 * @param array         $items         Orders, and any other rows the list holds.
	 * @param callable|null $get_timestamp When an item happened, as a timestamp. Defaults to the order's creation date.
	 * @return array[] Rows, each with a `type` (`payment`, `refund` or `refund-pending`),
	 *                 the `item` it belongs to, its `timestamp`, and for refunds the `amount`.
	 */
	public static function get_billing_rows( array $items, ?callable $get_timestamp = null ): array {
		$get_timestamp = $get_timestamp ?? function( $item ) {
			$created = $item->get_date_created();
			return $created ? $created->getTimestamp() : 0;
		};
		$rows          = [];
		foreach ( $items as $item ) {
			if ( ! is_object( $item ) ) {
				continue;
			}
			if ( $item instanceof \WC_Order && ! is_a( $item, 'WC_Subscription' ) ) {
				$pending = self::get_pending_refund_row( $item );
				if ( $pending ) {
					$rows[] = $pending;
				}
				$refunds = (float) $item->get_total_refunded() > 0 && method_exists( $item, 'get_refunds' ) ? (array) $item->get_refunds() : [];
				foreach ( $refunds as $refund ) {
					$amount = (float) $refund->get_amount();
					if ( $amount <= 0 ) {
						continue;
					}
					$date   = $refund->get_date_created();
					$rows[] = [
						'type'      => 'refund',
						'item'      => $item,
						'timestamp' => $date ? $date->getTimestamp() : (int) $get_timestamp( $item ),
						'amount'    => $amount,
					];
				}
			}
			$rows[] = [
				'type'      => 'payment',
				'item'      => $item,
				'timestamp' => (int) $get_timestamp( $item ),
			];
		}
		usort(
			$rows,
			function( $a, $b ) {
				return $b['timestamp'] <=> $a['timestamp'];
			}
		);
		return $rows;
	}

	/**
	 * The row for a refund a canceled gift's order still needs from the publisher, dated
	 * when the gift was canceled, for the amount not yet refunded.
	 *
	 * @param \WC_Order $order The order.
	 * @return array|null The row, or null when no refund is owed.
	 */
	private static function get_pending_refund_row( $order ): ?array {
		if ( ! class_exists( Gift_Subscriptions::class ) || ! $order->get_meta( Gift_Subscriptions::ORDER_META_REFUND ) ) {
			return null;
		}
		$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) \wc_get_price_decimals() : 2;
		$owed     = round( (float) $order->get_total() - (float) $order->get_total_refunded(), $decimals );
		if ( $owed <= 0 ) {
			return null;
		}
		$timestamp = 0;
		if ( function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			foreach ( \wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'parent' ] ) as $subscription ) {
				$timestamp = Gift_Subscriptions::get_canceled_time( $subscription );
				if ( $timestamp ) {
					break;
				}
			}
		}
		if ( ! $timestamp ) {
			$created   = $order->get_date_created();
			$timestamp = $created ? $created->getTimestamp() : 0;
		}
		return [
			'type'      => 'refund-pending',
			'item'      => $order,
			'timestamp' => $timestamp,
			'amount'    => $owed,
		];
	}

	/**
	 * Render the date of a refund row in a billing history.
	 *
	 * @param array $row A refund row, from get_billing_rows().
	 */
	public static function render_refund_date( array $row ): void {
		?>
		<time datetime="<?php echo \esc_attr( \wp_date( 'Y-m-d', $row['timestamp'] ) ); ?>"><?php echo \esc_html( \wp_date( \wc_date_format(), $row['timestamp'] ) ); ?></time>
		<?php
	}

	/**
	 * Render the status of a refund row in a billing history: a recorded refund takes the
	 * icon of the payment it reverses, in the error color, and one still owed is a warning.
	 *
	 * @param array $row A refund row, from get_billing_rows().
	 */
	public static function render_refund_status( array $row ): void {
		if ( 'refund-pending' === $row['type'] ) {
			self::print_status( 'warning', 'pending', __( 'Refund pending', 'newspack-plugin' ) );
			return;
		}
		self::print_status( 'error', self::get_status_icon( 'completed' ), __( 'Refunded', 'newspack-plugin' ) );
	}

	/**
	 * Render the amount of a refund row in a billing history as a negative amount, with
	 * text that tells screen reader users it is a refund.
	 *
	 * @param array $row A refund row, from get_billing_rows().
	 */
	public static function render_refund_amount( array $row ): void {
		echo \wp_kses_post( self::get_refund_amount_markup( $row ) );
	}

	/**
	 * A refund row's amount as a negative amount, with text that tells screen reader
	 * users it is a refund.
	 *
	 * @param array $row A refund row, from get_billing_rows().
	 * @return string The markup.
	 */
	public static function get_refund_amount_markup( array $row ): string {
		$price = \wc_price( $row['amount'], [ 'currency' => $row['item']->get_currency() ] );
		$text  = html_entity_decode( \wp_strip_all_tags( $price ), ENT_QUOTES, 'UTF-8' );
		$label = 'refund-pending' === $row['type']
			/* translators: %s: the amount still to be refunded. */
			? sprintf( __( '%s to be refunded', 'newspack-plugin' ), $text )
			/* translators: %s: the amount refunded. */
			: sprintf( __( 'Refund of %s', 'newspack-plugin' ), $text );
		return '<span aria-hidden="true">&minus;' . $price . '</span><span class="screen-reader-text">' . \esc_html( $label ) . '</span>';
	}

	/**
	 * Render the order number cell of the Orders and Billing history tables, with the
	 * chevron the stacked phone layout shows at the end of each row. A paid donation or
	 * subscription payment opens its invoice in a new tab, and an unpaid one has nothing
	 * to open, so its number is plain text; the status cell offers "Pay now", except for
	 * a failed renewal whose subscription's notice carries the Pay button. Any other
	 * order opens its order page.
	 *
	 * A refund row links where its payment's row does, and its label says which refund it is.
	 *
	 * @param \WC_Order $order    Order.
	 * @param string    $row_type The row's type, from get_billing_rows(): `payment`, `refund` or `refund-pending`.
	 */
	public static function render_order_number_column( $order, $row_type = 'payment' ): void {
		/* translators: %s: the order number. */
		$number      = sprintf( _x( '#%s', 'hash before order number', 'newspack-plugin' ), $order->get_order_number() );
		$invoice_url = My_Account_Invoices::get_row_invoice_url( $order );
		if ( ! $invoice_url && My_Account_Invoices::opens_invoice( $order ) ) {
			echo \esc_html( $number );
			return;
		}
		$order_number = $order->get_order_number();
		if ( $invoice_url ) {
			$url    = $invoice_url;
			$labels = [
				/* translators: %s: the order number. */
				'refund'         => __( 'View invoice for order number %s, refunded (opens in a new tab)', 'newspack-plugin' ),
				/* translators: %s: the order number. */
				'refund-pending' => __( 'View invoice for order number %s, refund pending (opens in a new tab)', 'newspack-plugin' ),
				/* translators: %s: the order number. */
				'payment'        => __( 'View invoice for order number %s (opens in a new tab)', 'newspack-plugin' ),
			];
		} else {
			$url    = $order->get_view_order_url();
			$labels = [
				/* translators: %s: the order number. */
				'refund'         => __( 'View order number %s, refunded', 'newspack-plugin' ),
				/* translators: %s: the order number. */
				'refund-pending' => __( 'View order number %s, refund pending', 'newspack-plugin' ),
				/* translators: %s: the order number. */
				'payment'        => __( 'View order number %s', 'newspack-plugin' ),
			];
		}
		$label = sprintf( $labels[ $row_type ] ?? $labels['payment'], $order_number );
		?>
		<a href="<?php echo \esc_url( $url ); ?>"<?php echo $invoice_url ? ' target="_blank" rel="noopener"' : ''; ?> aria-label="<?php echo \esc_attr( $label ); ?>">
			<?php echo \esc_html( $number ); ?>
			<?php Newspack_UI_Icons::print_svg( 'chevronRight' ); ?>
		</a>
		<?php
	}

	/**
	 * An order's actions for the order page header, as plugins have filtered them, without
	 * View, which would link to the page itself. Cancel reads "Cancel order" and comes last.
	 *
	 * @param \WC_Order $order The order.
	 * @return array[] Actions keyed by slug, each with a `url` and a `name`.
	 */
	public static function get_order_actions( $order ): array {
		$actions = array_diff_key( \wc_get_account_orders_actions( $order ), [ 'view' => true ] );
		if ( ! empty( $actions['cancel'] ) ) {
			$cancel_action         = $actions['cancel'];
			$cancel_action['name'] = __( 'Cancel order', 'newspack-plugin' );
			unset( $actions['cancel'] );
			$actions['cancel'] = $cancel_action;
		}
		return $actions;
	}

	/**
	 * Render the modal that confirms cancelling an order on the order page. Its confirm
	 * button gets the "Cancel order" link's URL from the my-account script.
	 */
	public static function cancel_order_modal(): void {
		if ( ! \is_user_logged_in() || 'view-order' !== \WC()->query->get_current_endpoint() ) {
			return;
		}
		Newspack_UI::generate_modal(
			[
				'id'      => 'confirm-order-cancellation',
				'title'   => __( 'Cancel order', 'newspack-plugin' ),
				'content' => '<p>' . \esc_html__( 'The order will be canceled and can no longer be paid. You can\'t undo this.', 'newspack-plugin' ) . '</p>',
				'actions' => [
					'confirm' => [
						'label' => __( 'Cancel order', 'newspack-plugin' ),
						'type'  => 'destructive',
						'url'   => '#',
					],
					'cancel'  => [
						'label'  => __( 'Keep order', 'newspack-plugin' ),
						'type'   => 'outline',
						'action' => 'close',
					],
				],
			]
		);
	}

	/**
	 * Drop the actions column from the Orders table. The order number links to the
	 * order, whose page lists the order's actions; "Pay now" sits in the status cell.
	 *
	 * @param array $columns Orders table columns.
	 * @return array Orders table columns.
	 */
	public static function orders_columns( array $columns ): array {
		unset( $columns['order-actions'] );
		return $columns;
	}
}
My_Account_UI_V1::init();
