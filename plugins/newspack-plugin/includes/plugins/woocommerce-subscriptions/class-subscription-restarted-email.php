<?php
/**
 * Confirms to a reader that a subscription or recurring donation they canceled will continue.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the "Cancellation undone" email when a reader keeps a subscription or
 * recurring donation they had canceled, from "Keep subscription" or "Keep donation"
 * in My Account.
 *
 * Only the reader's own change sends it: WooCommerce Subscriptions fires the
 * customer hook this listens to for changes made from My Account, never for an
 * admin's. "Restart donation" on a donation that has already ended goes through
 * checkout as a new donation, whose receipt is the confirmation, so it gets no email
 * here. WooCommerce Subscriptions' own "Reactivated subscription" email goes to the
 * site admin, not the reader.
 */
final class Subscription_Restarted_Email {
	const EMAIL_TYPE = 'reader-revenue-subscription-restarted';

	/**
	 * Subscriptions moved from pending cancellation to active in this request, keyed
	 * by subscription ID.
	 *
	 * @var array<int, true>
	 */
	private static array $restarted = [];

	/**
	 * Hook into WooCommerce Subscriptions.
	 */
	public static function init(): void {
		if ( ! WooCommerce_Subscriptions::is_enabled() ) {
			return;
		}
		add_filter( 'newspack_email_configs', [ __CLASS__, 'add_email_config' ] );
		add_filter( 'newspack_email_preview_substitutions', [ __CLASS__, 'add_preview_substitutions' ], 11, 2 );
		add_action( 'woocommerce_subscription_status_pending-cancel_to_active', [ __CLASS__, 'remember_restart' ] );
		add_action( 'woocommerce_customer_changed_subscription_to_active', [ __CLASS__, 'handle_customer_reactivation' ] );
	}

	/**
	 * Register the email.
	 *
	 * @param array $configs Email configs.
	 * @return array
	 */
	public static function add_email_config( $configs ) {
		$configs[ self::EMAIL_TYPE ] = [
			'name'                   => self::EMAIL_TYPE,
			'category'               => 'reader-revenue',
			'chip'                   => 'reader-revenue',
			'recipient'              => 'reader',
			'recommended'            => true,
			'label'                  => __( 'Cancellation undone', 'newspack-plugin' ),
			'description'            => __( 'Email sent to the reader after they keep a subscription or recurring donation they had canceled.', 'newspack-plugin' ),
			'trigger_description'    => __( 'Sent when a reader keeps a subscription or recurring donation they had canceled.', 'newspack-plugin' ),
			'template'               => dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-revenue-emails/subscription-restarted.php',
			'editor_notice'          => __( 'This email is sent when a reader keeps a subscription or recurring donation they had canceled, before it ended.', 'newspack-plugin' ),
			'from_email'             => Reader_Revenue_Emails::get_from_email(),
			'available_placeholders' => Reader_Lifecycle_Emails::with_common_placeholders(
				[
					[
						'label'    => __( 'the customer billing first name', 'newspack-plugin' ),
						'template' => '*BILLING_FIRST_NAME*',
					],
					[
						'label'    => __( '"subscription" or "donation"', 'newspack-plugin' ),
						'template' => '*RECURRING_TYPE*',
					],
					[
						'label'    => __( 'the next payment date, empty when there is none', 'newspack-plugin' ),
						'template' => '*NEXT_PAYMENT_DATE*',
					],
					[
						'label'    => __( '"View subscription" or "View donation"', 'newspack-plugin' ),
						'template' => '*BUTTON_TEXT*',
					],
					[
						'label'    => __( 'link to the subscription or donation in My Account', 'newspack-plugin' ),
						'template' => '*SUBSCRIPTION_URL*',
					],
					[
						'label'    => __( 'the heading, worded for a subscription or a donation', 'newspack-plugin' ),
						'template' => '*RESTARTED_TITLE*',
					],
					[
						'label'    => __( 'what continues and the next payment date, worded for a subscription or a donation', 'newspack-plugin' ),
						'template' => '*RESTARTED_MESSAGE*',
					],
					Reader_Lifecycle_Emails::get_footer_note_placeholder(),
				]
			),
		];
		return $configs;
	}

	/**
	 * Sample button label for the preview.
	 *
	 * @param array $substitutions Substitutions by bucket.
	 * @param int   $post_id       Email post ID.
	 * @return array
	 */
	public static function add_preview_substitutions( $substitutions, $post_id ) {
		return Reader_Lifecycle_Emails::set_preview_button_text( $substitutions, $post_id, self::EMAIL_TYPE, __( 'View subscription', 'newspack-plugin' ) );
	}

	/**
	 * Note a subscription that left pending cancellation, which the customer hook
	 * fired right after can't tell apart from a reactivation from on hold. Whoever
	 * reactivated it, the reader or an admin, a later cancellation gets its own
	 * cancellation email.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 */
	public static function remember_restart( $subscription ): void {
		if ( ! $subscription instanceof \WC_Subscription ) {
			return;
		}
		self::$restarted[ (int) $subscription->get_id() ] = true;
		if ( $subscription->get_meta( WooCommerce_Connection::CANCELLATION_EMAIL_SENT_META ) ) {
			$subscription->delete_meta_data( WooCommerce_Connection::CANCELLATION_EMAIL_SENT_META );
			$subscription->save_meta_data();
		}
	}

	/**
	 * Forget the subscriptions noted in this request.
	 */
	public static function reset(): void {
		self::$restarted = [];
	}

	/**
	 * Send the email when the reader keeps a subscription they had canceled.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return bool Whether the email was sent.
	 */
	public static function handle_customer_reactivation( $subscription ): bool {
		if ( ! $subscription instanceof \WC_Subscription || empty( self::$restarted[ (int) $subscription->get_id() ] ) ) {
			return false;
		}
		unset( self::$restarted[ (int) $subscription->get_id() ] );
		if ( ! $subscription->has_status( 'active' ) ) {
			return false;
		}

		return Reader_Lifecycle_Emails::send(
			self::EMAIL_TYPE,
			Reader_Lifecycle_Emails::get_recipient( $subscription ),
			function () use ( $subscription ) {
				$is_donation  = Reader_Lifecycle_Emails::is_donation( $subscription );
				$next_payment = (int) $subscription->get_time( 'next_payment' );
				$next_date    = Reader_Lifecycle_Emails::format_date( $next_payment );
				$site_title   = Reader_Lifecycle_Emails::get_site_title();
				if ( $is_donation ) {
					$title = __( 'Your donation will continue', 'newspack-plugin' );
					$message = $next_date
						/* translators: 1: site title. 2: next payment date. */
						? sprintf( __( 'Your donation to %1$s is no longer set to end. Your next payment is on %2$s.', 'newspack-plugin' ), $site_title, $next_date )
						/* translators: %s: site title. */
						: sprintf( __( 'Your donation to %s is no longer set to end.', 'newspack-plugin' ), $site_title );
				} else {
					$title = __( 'Your subscription will continue', 'newspack-plugin' );
					$message = $next_date
						/* translators: 1: site title. 2: next payment date. */
						? sprintf( __( 'Your subscription to %1$s is no longer set to end. Your next payment is on %2$s.', 'newspack-plugin' ), $site_title, $next_date )
						/* translators: %s: site title. */
						: sprintf( __( 'Your subscription to %s is no longer set to end.', 'newspack-plugin' ), $site_title );
				}
				return [
					[
						'template' => '*BILLING_FIRST_NAME*',
						'value'    => esc_html( Reader_Lifecycle_Emails::get_first_name( $subscription ) ),
					],
					[
						'template' => '*RECURRING_TYPE*',
						'value'    => Reader_Lifecycle_Emails::get_recurring_type( $subscription ),
					],
					[
						'template' => '*NEXT_PAYMENT_DATE*',
						'value'    => $next_date,
					],
					[
						'template' => '*RESTARTED_TITLE*',
						'value'    => $title,
					],
					[
						'template' => '*RESTARTED_MESSAGE*',
						'value'    => $message,
					],
					[
						'template' => '*BUTTON_TEXT*',
						'value'    => $is_donation ? __( 'View donation', 'newspack-plugin' ) : __( 'View subscription', 'newspack-plugin' ),
					],
					[
						'template' => '*SUBSCRIPTION_URL*',
						'value'    => esc_url( $subscription->get_view_order_url() ),
					],
					[
						'template' => '*FOOTER_NOTE*',
						'value'    => Reader_Lifecycle_Emails::get_footer_note( $subscription ),
					],
				];
			}
		);
	}
}
