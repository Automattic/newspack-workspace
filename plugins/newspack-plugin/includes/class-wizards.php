<?php
/**
 * Newspack Wizards manager.
 *
 * @package Newspack
 */

namespace Newspack;

use Newspack\Wizards\Newspack\Newspack_Settings;
use Newspack\Memberships;

defined( 'ABSPATH' ) || exit;

/**
 * Manages the wizards.
 */
class Wizards {

	/**
	 * Address of the Newspack Design System site.
	 *
	 * @var string
	 */
	const DESIGN_SYSTEM_URL = 'https://npds.space.fast/';

	/**
	 * Information about all of the wizards.
	 * See `init` for structure of the data.
	 *
	 * @var array
	 */
	protected static $wizards = [];

	/**
	 * Initialize.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'init_wizards' ] );
		// Allow custom menu order.
		add_filter( 'custom_menu_order', '__return_true' );
		// Fix menu order for wizards with parent menu items.
		add_filter( 'menu_order', [ __CLASS__, 'menu_order' ], 11 );
		// WordPress 7.2 reports an unregistered page as not found, earlier versions as access denied.
		add_action( 'wp_admin_page_not_found', [ __CLASS__, 'redirect_components_demo' ] );
		add_action( 'admin_page_access_denied', [ __CLASS__, 'redirect_components_demo' ] );
	}

	/**
	 * Send old links to the removed Components Demo page to the Newspack Design System site.
	 *
	 * Core rejects an unregistered page before `admin_init` runs, so the hooks it
	 * fires just before the error are the last chance to redirect.
	 */
	public static function redirect_components_demo() {
		global $plugin_page;
		if ( 'newspack-components-demo' !== $plugin_page || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		add_filter(
			'allowed_redirect_hosts',
			function ( $hosts ) {
				$hosts[] = wp_parse_url( self::DESIGN_SYSTEM_URL, PHP_URL_HOST );
				return $hosts;
			}
		);
		wp_safe_redirect( self::DESIGN_SYSTEM_URL );
		exit;
	}

	/**
	 * Initialize wizards.
	 */
	public static function init_wizards() {
		self::$wizards = [
			// v2 Information Architecture.
			'newspack-dashboard'      => new Newspack_Dashboard(),
			'setup'                   => new Setup_Wizard(),
			'newspack-settings'       => new Newspack_Settings(
				[
					'sections' => [
						'custom-events'    => 'Newspack\Wizards\Newspack\Custom_Events_Section',
						'social-pixels'    => 'Newspack\Wizards\Newspack\Pixels_Section',
						'recirculation'    => 'Newspack\Wizards\Newspack\Recirculation_Section',
						'syndication'      => 'Newspack\Wizards\Newspack\Syndication_Section',
						'seo'              => 'Newspack\Wizards\Newspack\Seo_Section',
						'collections'      => 'Newspack\Wizards\Newspack\Collections_Section',
						'print'            => 'Newspack\Wizards\Newspack\Print_Section',
						'nextdoor'         => 'Newspack\Wizards\Newspack\Nextdoor_Section',
						'primary-category' => 'Newspack\Wizards\Newspack\Primary_Category_Section',
						'privacy'          => 'Newspack\Wizards\Newspack\Privacy_Section',
					],
				]
			),
			'advertising-display-ads' => new Advertising_Display_Ads(),
			'advertising-sponsors'    => new Advertising_Sponsors(),
			'audience'                => new Audience_Wizard(
				[
					'sections' => [
						'emails' => 'Newspack\Wizards\Newspack\Emails_Section',
					],
				]
			),
			'audience-campaigns'      => new Audience_Campaigns(),
			'audience-content-gates'  => new Audience_Content_Gates(),
			'audience-donations'      => new Audience_Donations(),
			'audience-integrations'   => new Audience_Integrations(),
			'newspack-subscribers'    => new Subscribers_Wizard(),
			'listings'                => new Listings_Wizard(),
			'network'                 => new Network_Wizard(),
			'newsletters'             => new Newsletters_Wizard(),
			'premium-newsletters'     => new Premium_Newsletters_Wizard(),
		];
		// Memberships sites get the page for its subscription configuration; every
		// Woo site with content gating gets it for the subscriber-commerce tabs.
		// Deliberately not gated on enforcement being live: a site migrating off
		// Memberships configures its rules first and deactivates Memberships after.
		if ( Memberships::is_active() || Subscriber_Commerce::is_admin_available() ) {
			self::$wizards['audience-subscriptions'] = new Audience_Subscriptions();
		}
		/**
		 * Enables the Plans (Subscription Products) page under Audience. The
		 * page additionally requires WooCommerce Subscriptions to be active,
		 * so defining this alone does not surface it on a site without Woo
		 * Subscriptions.
		 *
		 * @constant NEWSPACK_PLANS_UI
		 * @type     bool
		 * @default  Page not registered
		 * @status   draft
		 *
		 * @example define( 'NEWSPACK_PLANS_UI', true );
		 */
		if ( defined( 'NEWSPACK_PLANS_UI' ) && NEWSPACK_PLANS_UI && ( class_exists( 'WC_Subscriptions' ) || function_exists( 'wcs_get_subscriptions' ) ) ) {
			self::$wizards['audience-subscription-products'] = new Audience_Subscription_Products();
		}
		// Pricing Rules manager, available when the dynamic-pricing engine
		// plugin is active (it owns the rules REST API).
		if ( Dynamic_Pricing_Bridges::is_engine_active() ) {
			self::$wizards['audience-pricing-rules'] = new Audience_Pricing_Rules();
		}
	}

	/**
	 * Get a wizard's object.
	 *
	 * @param string $wizard_slug The wizard to get. Use slug from self::$wizards.
	 * @return Wizard | bool The wizard on success, false on failure.
	 */
	public static function get_wizard( $wizard_slug ) {
		if ( isset( self::$wizards[ $wizard_slug ] ) ) {
			return self::$wizards[ $wizard_slug ];
		}

		return false;
	}

	/**
	 * Get a wizard's URL.
	 *
	 * @param string $wizard_slug The wizard to get URL for. Use slug from self::$wizards.
	 * @return string | bool The URL on success, false on failure.
	 */
	public static function get_url( $wizard_slug ) {
		$wizard = self::get_wizard( $wizard_slug );
		if ( $wizard ) {
			return $wizard->get_url();
		}

		return false;
	}

	/**
	 * Get all the URLs for all the wizards.
	 *
	 * @return array of slug => URL pairs.
	 */
	public static function get_urls() {
		$urls = [];
		foreach ( self::$wizards as $slug => $wizard ) {
			$urls[ $slug ] = $wizard->get_url();
		}

		return $urls;
	}

	/**
	 * Get a wizard's name.
	 *
	 * @param string $wizard_slug The wizard to get name for. Use slug from self::$wizards.
	 * @return string | bool The name on success, false on failure.
	 */
	public static function get_name( $wizard_slug ) {
		$wizard = self::get_wizard( $wizard_slug );
		if ( $wizard ) {
			return $wizard->get_name();
		}

		return false;
	}

	/**
	 * Get whether a wizard is completed.
	 *
	 * @param string $wizard_slug The wizard to get completion for. Use slug from self::$wizards.
	 * @return bool True if completed. False otherwise.
	 */
	public static function is_completed( $wizard_slug ) {
		$wizard = self::get_wizard( $wizard_slug );
		if ( $wizard ) {
			return $wizard->is_completed();
		}

		return false;
	}

	/**
	 * Update menu order for wizards with parent menu items.
	 *
	 * @param array $menu_order The current menu order.
	 *
	 * @return array The updated menu order.
	 */
	public static function menu_order( $menu_order ) {
		$index = array_search( 'newspack-dashboard', $menu_order, true );
		if ( false === $index ) {
			return $menu_order;
		}
		$ordered_wizards = [];
		foreach ( self::$wizards as $slug => $wizard ) {
			if ( ! empty( $wizard->parent_menu ) && ! empty( $wizard->parent_menu_order ) ) {
				$ordered_wizards[ $wizard->parent_menu_order ] = $wizard->parent_menu;
			}
		}
		if ( empty( $ordered_wizards ) ) {
			return $menu_order;
		}
		ksort( $ordered_wizards );
		foreach ( array_reverse( $ordered_wizards ) as $menu_item ) {
			$key = array_search( $menu_item, $menu_order, true );
			if ( false === $key ) {
				continue;
			}
			array_splice( $menu_order, $key, 1 );
			array_splice( $menu_order, $index + 1, 0, $menu_item );
		}
		return $menu_order;
	}
}
Wizards::init();
