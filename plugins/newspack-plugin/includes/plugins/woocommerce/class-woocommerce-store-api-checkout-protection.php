<?php
/**
 * Protects the WooCommerce Store API checkout route from unattended orders.
 *
 * @package Newspack
 */

namespace Newspack;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Utilities\RateLimits;

defined( 'ABSPATH' ) || exit;

/**
 * Applies reCAPTCHA and a rate limit to `POST /wc/store/v1/checkout`.
 *
 * The classic checkout verifies reCAPTCHA on `woocommerce_checkout_process`, which
 * the Store API never fires, so a script holding a cart token could place orders on
 * a protected site. The Checkout block supplies a token through its own script.
 *
 * Express wallets post to this route too, and their buttons offer no moment to fetch
 * a token, so a verified wallet request is exempt. Its header and nonce are not proof,
 * since a script can read the nonce from a page that shows the buttons. For Stripe the
 * exemption rests on Stripe confirming that the payment method is an accepted wallet
 * that a script can't create with the site's publishable key alone: Apple Pay, Google
 * Pay, and Link where the gateway offers it. A payment method exempts one checkout a
 * day, and a confirmation token one checkout while Stripe shows it unused.
 * WooPayments has no such lookup for its confirmation tokens, so there the signal
 * alone decides. Either way the request must go to a gateway that takes a payment, and
 * the rate limits still apply.
 */
class WooCommerce_Store_API_Checkout_Protection {
	/**
	 * Checkout attempts one reader may make in a window. Leaves room for a reader
	 * retrying a declined card.
	 */
	const RATE_LIMIT = 5;

	/**
	 * Checkout attempts guests at one address may make in a window. Higher than a
	 * reader's, because readers behind one network share an address.
	 */
	const RATE_LIMIT_ADDRESS = 20;

	/**
	 * Length of a rate limit window, in seconds.
	 */
	const RATE_LIMIT_WINDOW = 60;

	/**
	 * REST error code for a request that failed reCAPTCHA.
	 */
	const ERROR_CAPTCHA = 'newspack_store_api_checkout_captcha';

	/**
	 * REST error code for a client over the rate limit.
	 */
	const ERROR_RATE_LIMIT = 'newspack_store_api_checkout_rate_limit';

	/**
	 * Seconds to wait for Stripe to describe a wallet payment.
	 */
	const STRIPE_LOOKUP_TIMEOUT = 10;

	/**
	 * Stripe payment method types exempt on their own, where the gateway offers them.
	 * Amazon Pay is left out: a script can create one with the publishable key, so
	 * Stripe's answer proves nothing about who is buying.
	 */
	const STRIPE_WALLET_TYPES = [ 'link' ];

	/**
	 * Seconds an exempted Stripe payment method or confirmation token stays spent.
	 */
	const STRIPE_SPENT_WINDOW = DAY_IN_SECONDS;

	/**
	 * Stripe gateway version that removed the non-deferred payment path, and with it
	 * the flag that chose between the two.
	 */
	const STRIPE_DEFERRED_ONLY_VERSION = '10.5.0';

	/**
	 * Stripe card wallets that are exempt.
	 */
	const STRIPE_CARD_WALLETS = [ 'apple_pay', 'google_pay' ];

	/**
	 * The wallet clients' request signatures, by gateway id. Each gateway verifies
	 * the same headers itself, and always sends one of the detail keys with a value
	 * from the wallet.
	 */
	const WALLETS = [
		'stripe'               => [
			'header'       => 'X-WCSTRIPE-EXPRESS-CHECKOUT',
			'nonce_header' => 'X-WCSTRIPE-EXPRESS-CHECKOUT-NONCE',
			'nonce_action' => 'wc_store_api_express_checkout',
			'detail_keys'  => [ 'wc-stripe-payment-method', 'wc-stripe-confirmation-token' ],
		],
		'woocommerce_payments' => [
			'header'       => 'X-WooPayments-Tokenized-Cart',
			'nonce_header' => 'X-WooPayments-Tokenized-Cart-Nonce',
			'nonce_action' => 'woopayments_tokenized_cart_nonce',
			'detail_keys'  => [ 'wcpay-payment-method', 'wcpay-confirmation-token' ],
		],
	];

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		// Fires after the cart is validated and before this request creates or updates the
		// draft order. Priority 1 so a refused request reaches no listener at the default
		// priority.
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', [ __CLASS__, 'protect_checkout' ], 1, 2 );

		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register_token_field();
		} else {
			add_action( 'woocommerce_blocks_loaded', [ __CLASS__, 'register_token_field' ] );
		}
	}

	/**
	 * Declare the token the Checkout block sends. The Store API keeps only the
	 * extension data an endpoint declares and drops the rest before any hook runs,
	 * so without this the token never reaches get_token().
	 */
	public static function register_token_field(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		\woocommerce_store_api_register_endpoint_data(
			[
				'endpoint'        => 'checkout', // CheckoutSchema::IDENTIFIER.
				'namespace'       => 'newspack',
				'schema_callback' => function () {
					return [
						'recaptcha_token' => [
							'description' => __( 'reCAPTCHA token for the checkout.', 'newspack-plugin' ),
							'type'        => [ 'string', 'null' ],
							'context'     => [],
						],
					];
				},
			]
		);
	}

	/**
	 * Refuse a checkout request that may not place an order.
	 *
	 * @param \WC_Customer|null $customer Customer. Unused.
	 * @param \WP_REST_Request  $request  Checkout request.
	 *
	 * @throws RouteException When the request is refused.
	 */
	public static function protect_checkout( $customer, $request ): void {
		if ( self::is_signed_woopay_request( $request ) ) {
			return;
		}

		self::check_rate_limits();

		if ( self::is_pay_for_order( $request ) ) {
			return;
		}

		if ( ! self::should_verify() || self::is_wallet_request( $request ) ) {
			return;
		}

		$check = Recaptcha::verify_captcha( self::get_token( $request ) );
		if ( \is_wp_error( $check ) ) {
			// The message travels as JSON and the client renders it, as with WooCommerce's own Store API errors.
			throw new RouteException( self::ERROR_CAPTCHA, $check->get_error_message(), 403 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Whether the checkout requires reCAPTCHA, leaving out the modal checkout's answer.
	 *
	 * The modal checkout exempts its validation pass, which never creates an order on the
	 * classic checkout, but a request to this route can carry the same flag and does. The
	 * copy bundled in this plugin already refuses the exemption to REST requests; the copy
	 * in the retired newspack-blocks plugin, which loads instead while that plugin is active,
	 * does not. Both register under the same class name, so this covers either one.
	 *
	 * @return bool
	 */
	private static function should_verify(): bool {
		$callback = [ 'Newspack_Blocks\Modal_Checkout', 'recaptcha_verify_captcha' ];
		$priority = \has_filter( 'newspack_recaptcha_verify_captcha', $callback );
		if ( false === $priority ) {
			return Recaptcha::should_verify_checkout( Recaptcha::get_checkout_url() );
		}
		\remove_filter( 'newspack_recaptcha_verify_captcha', $callback, $priority );
		try {
			return Recaptcha::should_verify_checkout( Recaptcha::get_checkout_url() );
		} finally {
			\add_filter( 'newspack_recaptcha_verify_captcha', $callback, $priority, 3 );
		}
	}

	/**
	 * Whether this is `POST /checkout/{id}`, which fires the same action and pays for
	 * an order that already exists. Its attempts still count towards the rate limits.
	 * The path decides, because a client can add an `id` parameter to the plain
	 * route, and routes match case-insensitively.
	 *
	 * @param \WP_REST_Request $request Checkout request.
	 *
	 * @return bool
	 */
	private static function is_pay_for_order( $request ): bool {
		return 1 === preg_match( '#/checkout/\d+/?$#i', $request->get_route() );
	}

	/**
	 * Whether this is WooPay, which calls the route from its own servers with no
	 * browser. Unlike a wallet nonce, the blog token signature can't be read from a
	 * page. It covers the whole HTTP request, and guests all share WooPay's address,
	 * so it also skips the rate limit.
	 *
	 * @param \WP_REST_Request $request Checkout request.
	 *
	 * @return bool
	 */
	private static function is_signed_woopay_request( $request ): bool {
		$check = [ '\WCPay\WooPay\WooPay_Session', 'has_valid_request_signature' ];
		return 'woocommerce_payments' === $request['payment_method'] && is_callable( $check ) && $check();
	}

	/**
	 * Whether a request carries its gateway's wallet signal, and the cart has to be
	 * paid for. A zero-total order never reaches a gateway, so a forged signal would
	 * place it outright. Totals are recalculated because this action runs after the
	 * request's address is applied, and that address can change them. Stripe is asked
	 * last, so a request that fails the cheap checks costs no API call.
	 *
	 * For Stripe the nonce is not checked: a cached page can serve one past its life,
	 * which would refuse a real wallet buyer, and Stripe's answer decides instead.
	 *
	 * @param \WP_REST_Request $request Checkout request.
	 *
	 * @return bool
	 */
	private static function is_wallet_request( $request ): bool {
		$wallet = self::WALLETS[ (string) $request['payment_method'] ] ?? null;
		if ( ! $wallet || 'true' !== $request->get_header( $wallet['header'] ) ) {
			return false;
		}
		$is_stripe = 'stripe' === $request['payment_method'];
		if ( ! $is_stripe && ! \wp_verify_nonce( (string) $request->get_header( $wallet['nonce_header'] ), $wallet['nonce_action'] ) ) {
			return false;
		}
		$data = self::get_payment_data( $request );
		if ( ! self::has_payment_details( $data, $wallet['detail_keys'] ) ) {
			return false;
		}
		\WC()->cart->calculate_totals();
		if ( ! \WC()->cart->needs_payment() ) {
			return false;
		}
		return ! $is_stripe || self::is_verified_stripe_wallet( $data );
	}

	/**
	 * Get the payment data as WooCommerce hands it to the gateway: keys through
	 * sanitize_key(), values through wc_clean(), the last of a repeated key winning.
	 * Reading it any other way would let a key in another case, or a repeat, carry
	 * something past these checks that the gateway then charges.
	 *
	 * @param \WP_REST_Request $request Checkout request.
	 *
	 * @return array
	 */
	private static function get_payment_data( $request ): array {
		$data = [];
		foreach ( (array) $request['payment_data'] as $item ) {
			if ( is_array( $item ) && isset( $item['key'] ) && is_scalar( $item['key'] ) ) {
				$data[ \sanitize_key( (string) $item['key'] ) ] = \wc_clean( $item['value'] ?? '' );
			}
		}
		return $data;
	}

	/**
	 * Whether the payment data has a non-empty string under one of the given keys.
	 *
	 * @param array    $data Payment data, from get_payment_data().
	 * @param string[] $keys Payment data keys.
	 *
	 * @return bool
	 */
	private static function has_payment_details( $data, $keys ): bool {
		foreach ( $keys as $key ) {
			if ( is_string( $data[ $key ] ?? null ) && '' !== $data[ $key ] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether Stripe confirms that what the request will be charged with is an accepted
	 * wallet: Apple Pay or Google Pay, or Link where the gateway enables it. Every
	 * payment method and confirmation token in the request must qualify, and each
	 * exempts one checkout only, so one wallet payment can't carry a stream of orders.
	 *
	 * Stripe charges exactly these only on its deferred-intent path, and only when no
	 * saved card or checkout session is named. Before 10.5.0 the gateway also had a
	 * non-deferred path, chosen by a flag its express clients always set. The first
	 * checks below are Stripe's own tests for those. Any failure to get an answer
	 * refuses the exemption, and the request then needs a reCAPTCHA token like any
	 * other.
	 *
	 * @param array $data Payment data, from get_payment_data().
	 *
	 * @return bool
	 */
	private static function is_verified_stripe_wallet( $data ): bool {
		$has_other_path = ! defined( 'WC_STRIPE_VERSION' ) || version_compare( (string) WC_STRIPE_VERSION, self::STRIPE_DEFERRED_ONLY_VERSION, '<' );
		if ( $has_other_path && empty( $data['wc-stripe-is-deferred-intent'] ) ) {
			return false;
		}
		if ( isset( $data['wc-stripe-payment-token'] ) && 'new' !== $data['wc-stripe-payment-token'] ) {
			return false;
		}
		if ( ! empty( $data['wc_stripe_checkout_session_id'] ) ) {
			return false;
		}
		if ( ! class_exists( 'WC_Stripe_API' ) ) {
			return false;
		}

		$lookups = [];
		foreach ( [
			'wc-stripe-payment-method'     => 'pm',
			'wc-stripe-confirmation-token' => 'ctoken',
		] as $key => $prefix ) {
			$id = $data[ $key ] ?? '';
			if ( '' === $id ) {
				continue;
			}
			// The id becomes part of an API path, so it must be the kind its field expects and nothing more.
			if ( ! is_string( $id ) || 1 !== preg_match( '/^' . $prefix . '_[A-Za-z0-9]+\z/', $id ) ) {
				return false;
			}
			$lookups[ $prefix ] = $id;
		}
		if ( ! $lookups ) {
			return false;
		}

		$cap_timeout = function ( $args, $url ) {
			if ( 0 === strpos( (string) $url, 'https://api.stripe.com/' ) ) {
				$args['timeout'] = min( (float) ( $args['timeout'] ?? self::STRIPE_LOOKUP_TIMEOUT ), self::STRIPE_LOOKUP_TIMEOUT );
			}
			return $args;
		};
		// Lowers Stripe's own 70 second timeout for this one call; a wallet buyer is waiting on it.
		\add_filter( 'http_request_args', $cap_timeout, PHP_INT_MAX, 2 ); // phpcs:ignore WordPressVIPMinimum.Hooks.RestrictedHooks.http_request_args
		try {
			foreach ( $lookups as $prefix => $id ) {
				if ( 'pm' === $prefix ) {
					$object = \WC_Stripe_API::get_payment_method( $id );
				} else {
					$token  = \WC_Stripe_API::retrieve( 'confirmation_tokens/' . $id );
					$object = self::is_unused_confirmation_token( $token ) ? ( $token->payment_method_preview ?? null ) : null;
				}
				if ( ! self::is_accepted_stripe_wallet( $object ) ) {
					return false;
				}
			}
			// Spend every id only once all have qualified, so a refusal spends none.
			foreach ( $lookups as $id ) {
				if ( ! self::spend( 'newspack_stripe_wallet_' . md5( $id ), self::STRIPE_SPENT_WINDOW ) ) {
					return false;
				}
			}
			return true;
		} catch ( \Throwable $e ) {
			return false;
		} finally {
			\remove_filter( 'http_request_args', $cap_timeout, PHP_INT_MAX );
		}
	}

	/**
	 * Whether a confirmation token is one Stripe still accepts and no payment has used.
	 *
	 * @param mixed $token What Stripe returned.
	 *
	 * @return bool
	 */
	private static function is_unused_confirmation_token( $token ): bool {
		if ( ! is_object( $token ) || ! empty( $token->error ) ) {
			return false;
		}
		if ( ! empty( $token->payment_intent ) || ! empty( $token->setup_intent ) ) {
			return false;
		}
		return empty( $token->expires_at ) || (int) $token->expires_at > time();
	}

	/**
	 * Mark a key used, once per window. At most one call in a window is true, however
	 * many requests race for it; racing calls may all be false. Without WooCommerce's
	 * rate limit storage nothing can be recorded, so it refuses.
	 *
	 * @param string $key     Key, unique to what is spent.
	 * @param int    $seconds Window, in seconds.
	 *
	 * @return bool
	 */
	private static function spend( string $key, int $seconds ): bool {
		$state = self::count_attempt( $key, 1, $seconds );
		return null !== $state && 0 < (int) $state->remaining;
	}

	/**
	 * Whether a Stripe payment method, or a confirmation token's preview of one, is
	 * an accepted wallet.
	 *
	 * @param mixed $payment_method What Stripe returned.
	 *
	 * @return bool
	 */
	private static function is_accepted_stripe_wallet( $payment_method ): bool {
		if ( ! is_object( $payment_method ) || ! empty( $payment_method->error ) ) {
			return false;
		}
		$type = $payment_method->type ?? '';
		if ( in_array( $type, self::STRIPE_WALLET_TYPES, true ) ) {
			return self::stripe_gateway_offers( $type );
		}
		return 'card' === $type && in_array( $payment_method->card->wallet->type ?? '', self::STRIPE_CARD_WALLETS, true );
	}

	/**
	 * Whether the Stripe gateway has a payment method type turned on. Its express
	 * buttons check this list before they render, so a buyer who sees a Link button
	 * is on a site where it answers true, and a site where it answers false offers
	 * no such button. No answer refuses the exemption.
	 *
	 * @param string $type Stripe payment method type.
	 *
	 * @return bool
	 */
	private static function stripe_gateway_offers( string $type ): bool {
		if ( ! class_exists( 'WC_Stripe' ) || ! method_exists( 'WC_Stripe', 'get_instance' ) ) {
			return false;
		}
		$stripe = \WC_Stripe::get_instance();
		if ( ! is_object( $stripe ) || ! method_exists( $stripe, 'get_main_stripe_gateway' ) ) {
			return false;
		}
		$gateway = $stripe->get_main_stripe_gateway();
		if ( ! is_object( $gateway ) || ! method_exists( $gateway, 'get_upe_enabled_payment_method_ids' ) ) {
			return false;
		}
		$enabled = $gateway->get_upe_enabled_payment_method_ids();
		return is_array( $enabled ) && in_array( $type, $enabled, true );
	}

	/**
	 * Get the token the Checkout block sent. Never null, which would have
	 * verify_captcha() read a form body instead.
	 *
	 * @param \WP_REST_Request $request Checkout request.
	 *
	 * @return string
	 */
	private static function get_token( $request ): string {
		$extensions = $request['extensions'];
		$token      = is_array( $extensions ) ? ( $extensions['newspack']['recaptcha_token'] ?? '' ) : '';
		return is_string( $token ) ? \sanitize_text_field( $token ) : '';
	}

	/**
	 * Count a checkout attempt and refuse a client over either limit: one for each
	 * reader, and a looser one for all the guests at an address. A signed-in reader
	 * is counted by account, a guest by cart session. A script can start a new
	 * session for each order, which is what the address limit is for.
	 *
	 * @throws RouteException When the client is over a limit.
	 */
	private static function check_rate_limits(): void {
		$user_id = \get_current_user_id();
		if ( $user_id ) {
			self::check_rate_limit( 'reader', 'user_' . $user_id, self::RATE_LIMIT );
			return;
		}
		// REMOTE_ADDR is the client on Atomic, and unlike the forwarded headers a client can't set it.
		$address = self::get_address_key( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) ); // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		self::check_rate_limit( 'address', $address, self::RATE_LIMIT_ADDRESS );

		$session = isset( \WC()->session ) && is_object( \WC()->session ) && method_exists( \WC()->session, 'get_customer_id' ) ? (string) \WC()->session->get_customer_id() : '';
		if ( '' !== $session ) {
			self::check_rate_limit( 'reader', 'session_' . $session, self::RATE_LIMIT );
		}
	}

	/**
	 * The address a guest is counted by. An IPv6 client is usually given a whole /64,
	 * so it is counted by that prefix; anything else is counted as it is.
	 *
	 * @param string $address Client IP address.
	 *
	 * @return string
	 */
	private static function get_address_key( string $address ): string {
		if ( false === filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $address;
		}
		$packed = inet_pton( $address );
		// An IPv4 address written as IPv6 stays one address.
		if ( false === $packed || str_starts_with( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return $address;
		}
		return inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}

	/**
	 * Count an attempt against one limit, and refuse it when over.
	 *
	 * @param string $scope   `reader` or `address`.
	 * @param string $client  Who is counted within the scope.
	 * @param int    $default Attempts allowed by default.
	 *
	 * @throws RouteException When the client is over the limit.
	 */
	private static function check_rate_limit( string $scope, string $client, int $default ): void {
		/**
		 * Filters how many checkout attempts a client may make in a minute.
		 *
		 * Each reader is limited, and so is each address, which all its guests share.
		 * Behind a proxy that hides client addresses, every guest shares one address,
		 * so raise the `address` limit there. Return 0 to turn a limit off.
		 *
		 * @param int    $limit  Attempts allowed. Default 5 for a reader, 20 for an address.
		 * @param string $client For a reader, `user_` and the user ID, or `session_` and the
		 *                       cart session's customer ID. For an address, the IP address,
		 *                       or an IPv6 address's /64 prefix.
		 * @param string $scope  `reader` or `address`.
		 */
		$limit = (int) \apply_filters( 'newspack_store_api_checkout_rate_limit', $default, $client, $scope );
		if ( 0 >= $limit ) {
			return;
		}
		$state = self::count_attempt( 'newspack_checkout_' . $scope . '_' . md5( $client ), $limit, self::RATE_LIMIT_WINDOW );
		if ( null !== $state && 0 >= (int) $state->remaining ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new RouteException(
				self::ERROR_RATE_LIMIT,
				__( 'Please wait a moment before trying to complete this transaction again.', 'newspack-plugin' ),
				429
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Count one use of a key, atomically, in WooCommerce's rate limit storage.
	 *
	 * Counted here rather than through WooCommerce's own limiter so that checkouts
	 * inside a batch request count too, and its `rate_limit_checkout` feature is a
	 * store setting. update_rate_limit() clamps at zero, so the limit is raised by
	 * one to tell the last allowed use from the first refused one.
	 *
	 * In the second a window expires, update_rate_limit() still counts against the
	 * old row but reads nothing back, and reports a whole new window. Any read-back
	 * above the limit is reported as over it, so that second fails closed instead of
	 * letting every request through. So does a failed write or read of the storage,
	 * which reports the same blank window, and a limit filtered lower mid-window,
	 * until the window ends.
	 *
	 * @param string $key     Key.
	 * @param int    $limit   Uses allowed in the window.
	 * @param int    $seconds Window, in seconds.
	 *
	 * @return object|null The state, whose `remaining` is 0 once over the limit, or
	 *                     null without the storage.
	 */
	private static function count_attempt( string $key, int $limit, int $seconds ): ?object {
		if ( ! class_exists( RateLimits::class ) ) {
			return null;
		}
		$set_options = function ( $options ) use ( $limit, $seconds ) {
			return array_merge(
				(array) $options,
				[
					'limit'   => $limit + 1,
					'seconds' => $seconds,
				]
			);
		};
		\add_filter( 'woocommerce_store_api_rate_limit_options', $set_options, PHP_INT_MAX );
		try {
			$state = RateLimits::update_rate_limit( $key );
		} finally {
			\remove_filter( 'woocommerce_store_api_rate_limit_options', $set_options, PHP_INT_MAX );
		}
		if ( (int) $state->remaining > $limit ) {
			$state            = clone $state;
			$state->remaining = 0;
		}
		return $state;
	}
}
WooCommerce_Store_API_Checkout_Protection::init();
