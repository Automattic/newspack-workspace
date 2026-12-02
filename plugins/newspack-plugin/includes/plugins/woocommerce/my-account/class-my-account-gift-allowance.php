<?php
/**
 * My Account: the gift allowance on the single subscription page.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Shows a reader how many articles they can still gift in the current period, under
 * the details of an active subscription.
 *
 * Reads the per-reader counts Content_Gifting keeps in user meta.
 */
class My_Account_Gift_Allowance {
	/**
	 * Initialize hooks.
	 */
	public static function init() {
		if ( ! Reader_Activation::is_enabled() ) {
			return;
		}
		\add_action( 'init', [ __CLASS__, 'register_hooks' ], 0 );
	}

	/**
	 * Register hooks once plugins have had the chance to choose the My Account version.
	 */
	public static function register_hooks() {
		if ( version_compare( WooCommerce_My_Account::get_version(), '1.0.0', '<' ) ) {
			return;
		}
		\add_action( 'woocommerce_subscription_details_table', [ __CLASS__, 'render' ], 20 );
	}

	/**
	 * Whether the allowance shows under a subscription: gifting is on, the subscription
	 * is active or about to end, and it is not a donation. It does not say whether the
	 * reader can gift a given article.
	 *
	 * @param int   $user_id      User ID.
	 * @param mixed $subscription The subscription being viewed.
	 * @return bool
	 */
	public static function is_available( int $user_id, $subscription ): bool {
		$available = $user_id > 0
			&& is_object( $subscription )
			&& Content_Gifting::can_use_gifting()
			&& $subscription->has_status( [ 'active', 'pending-cancel' ] )
			&& ! My_Account_Donations::is_donation_subscription( $subscription );
		/**
		 * Filters whether the gift allowance shows under a subscription.
		 *
		 * @param bool            $available    Whether the allowance shows.
		 * @param int             $user_id      User ID.
		 * @param \WC_Subscription $subscription The subscription being viewed.
		 */
		return (bool) \apply_filters( 'newspack_my_account_gift_allowance_available', $available, $user_id, $subscription );
	}

	/**
	 * The reader's gifting data, as Content_Gifting stores it.
	 *
	 * @param int $user_id User ID.
	 * @return array
	 */
	private static function get_limits( int $user_id ): array {
		$data = \get_user_meta( $user_id, Content_Gifting::META, true );
		return is_array( $data ) && is_array( $data['limits'] ?? null ) ? $data['limits'] : [];
	}

	/**
	 * How many articles the reader can still gift in the current period, and when the
	 * count resets, by the same period Content_Gifting counts against.
	 *
	 * @param int $user_id User ID.
	 * @return array{limit: int, used: int, remaining: int, resets_at: int} `resets_at` is 0
	 *               when the period has no end.
	 */
	public static function get_allowance( int $user_id ): array {
		$period = Content_Gifting::get_current_expiration_timestamp();
		$limit  = Content_Gifting::get_gifting_limit();
		$used   = (int) ( self::get_limits( $user_id )[ $period ] ?? 0 );
		return [
			'limit'     => $limit,
			'used'      => $used,
			'remaining' => max( 0, $limit - $used ),
			'resets_at' => (int) $period,
		];
	}

	/**
	 * Render the allowance under the subscription details.
	 *
	 * @param \WC_Subscription $subscription The subscription being viewed.
	 */
	public static function render( $subscription ) {
		$user_id = \get_current_user_id();
		if ( ! self::is_available( $user_id, $subscription ) ) {
			return;
		}
		\load_template(
			__DIR__ . '/templates/v1/gift-allowance.php',
			false,
			[
				'allowance'     => self::get_allowance( $user_id ),
				'interval'      => Content_Gifting::get_gifting_reset_interval(),
				'link_lifetime' => Content_Gifting::get_expiration_time_label(),
			]
		);
	}
}
My_Account_Gift_Allowance::init();
