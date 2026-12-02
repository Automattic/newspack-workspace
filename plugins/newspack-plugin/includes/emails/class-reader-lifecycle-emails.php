<?php
/**
 * Shared helpers for the emails that follow a reader's subscriptions, donations and account.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Sends lifecycle emails in the reader's language and words a subscription or a
 * recurring donation the way the rest of the product does.
 */
final class Reader_Lifecycle_Emails {
	/**
	 * Hook the preview samples.
	 */
	public static function init(): void {
		add_filter( 'newspack_email_preview_substitutions', [ __CLASS__, 'add_preview_substitutions' ], 10, 2 );
	}

	/**
	 * Placeholder descriptions shared by every email, for the email editor.
	 *
	 * @param array $placeholders The email's own placeholders.
	 * @return array
	 */
	public static function with_common_placeholders( array $placeholders ): array {
		return array_merge(
			$placeholders,
			[
				[
					'label'    => __( 'the contact email to your site (same as the "From" email address)', 'newspack-plugin' ),
					'template' => '*CONTACT_EMAIL*',
				],
				[
					'label'    => __( 'the site title', 'newspack-plugin' ),
					'template' => '*SITE_TITLE*',
				],
				[
					'label'    => __( 'the site url', 'newspack-plugin' ),
					'template' => '*SITE_URL*',
				],
			]
		);
	}

	/**
	 * Send an email to a reader in a given locale.
	 *
	 * The email post is looked up before the switch, so an email sent for the first
	 * time is saved in the site's language rather than in the first reader's.
	 *
	 * @param string   $type         Email config name.
	 * @param string   $to           Recipient's email address.
	 * @param string   $locale       Locale to send in.
	 * @param callable $placeholders Returns the placeholders, called in the locale.
	 * @return bool Whether the email was sent.
	 */
	public static function send( string $type, string $to, string $locale, callable $placeholders ): bool {
		if ( ! $to || ! Emails::can_send_email( $type ) ) {
			return false;
		}
		$use_locale = static function () use ( $locale ) {
			return $locale;
		};
		$switched = $locale ? switch_to_locale( $locale ) : false;
		if ( $locale ) {
			add_filter( 'newspack_email_locale', $use_locale );
		}
		try {
			return (bool) Emails::send_email( $type, $to, $placeholders() );
		} finally {
			remove_filter( 'newspack_email_locale', $use_locale );
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * The locale of the reader a subscription belongs to.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return string
	 */
	public static function get_locale( $subscription ): string {
		$user_id = (int) $subscription->get_customer_id();
		return $user_id ? get_user_locale( $user_id ) : get_locale();
	}

	/**
	 * Whether a subscription is a recurring donation.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return bool
	 */
	public static function is_donation( $subscription ): bool {
		return (bool) WooCommerce_Update_Payment_Notice::is_donation_subscription( $subscription );
	}

	/**
	 * The word for a subscription in reader copy.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return string
	 */
	public static function get_recurring_type( $subscription ): string {
		return self::is_donation( $subscription ) ? __( 'donation', 'newspack-plugin' ) : __( 'subscription', 'newspack-plugin' );
	}

	/**
	 * A date in the site's date format and timezone.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	public static function format_date( int $timestamp ): string {
		return $timestamp ? (string) wp_date( get_option( 'date_format', 'F j, Y' ), $timestamp ) : '';
	}

	/**
	 * The reader's first name from a subscription, or their account.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return string
	 */
	public static function get_first_name( $subscription ): string {
		$name = (string) $subscription->get_billing_first_name();
		if ( ! $name && $subscription->get_customer_id() ) {
			$name = (string) get_user_meta( (int) $subscription->get_customer_id(), 'first_name', true );
		}
		return $name;
	}

	/**
	 * The recipient of a subscription's emails.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return string
	 */
	public static function get_recipient( $subscription ): string {
		$email = (string) $subscription->get_billing_email();
		if ( ! $email && $subscription->get_customer_id() ) {
			$user  = get_userdata( (int) $subscription->get_customer_id() );
			$email = $user ? $user->user_email : '';
		}
		return $email;
	}

	/**
	 * Whether a change is being made by hand in wp-admin, rather than by the reader,
	 * a payment gateway or a scheduled job.
	 *
	 * @return bool
	 */
	public static function is_admin_action(): bool {
		return is_admin()
			&& ! wp_doing_ajax()
			&& ! wp_doing_cron()
			&& current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Sample button label for an email's preview.
	 *
	 * @param array  $substitutions Substitutions by bucket.
	 * @param int    $post_id       Email post ID.
	 * @param string $type          Email config name the label is for.
	 * @param string $label         Button label.
	 * @return array
	 */
	public static function set_preview_button_text( $substitutions, $post_id, string $type, string $label ) {
		if ( is_array( $substitutions ) && $post_id && get_post_meta( $post_id, Emails::EMAIL_CONFIG_NAME_META, true ) === $type ) {
			$substitutions['html']['*BUTTON_TEXT*'] = $label;
		}
		return $substitutions;
	}

	/**
	 * Sample values for the placeholders these emails add, for the email preview.
	 *
	 * @param array $substitutions Substitutions by bucket.
	 * @param int   $post_id       Email post ID.
	 * @return array
	 */
	public static function add_preview_substitutions( $substitutions, $post_id ) {
		if ( ! is_array( $substitutions ) ) {
			return $substitutions;
		}
		$date_format = get_option( 'date_format', 'F j, Y' );
		$last_year   = (string) ( (int) wp_date( 'Y' ) - 1 );

		$substitutions['html'] = array_merge(
			(array) ( $substitutions['html'] ?? [] ),
			[
				'*RECURRING_TYPE*'    => __( 'subscription', 'newspack-plugin' ),
				'*END_DATE*'          => wp_date( $date_format, strtotime( '+7 days' ) ),
				'*ENDING_DETAIL*'     => __( "You'll keep your access until then.", 'newspack-plugin' ),
				'*NEXT_PAYMENT_DATE*' => wp_date( $date_format, strtotime( '+30 days' ) ),
				'*STATEMENT_YEAR*'    => $last_year,
			]
		);
		$substitutions['url'] = array_merge(
			(array) ( $substitutions['url'] ?? [] ),
			[
				'*PAYMENT_URL*'   => '#',
				'*STATEMENT_URL*' => '#',
			]
		);
		$substitutions['raw'] = array_merge(
			(array) ( $substitutions['raw'] ?? [] ),
			[
				'*DONATION_TOTAL*' => esc_html( '$300.00' ),
			]
		);
		return $substitutions;
	}
}
Reader_Lifecycle_Emails::init();
