<?php
/**
 * Shared helpers for the emails that follow a reader's subscriptions, donations and account.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Sends lifecycle emails and words a subscription or a recurring donation the way
 * the rest of the product does.
 */
final class Reader_Lifecycle_Emails {
	/**
	 * How many admin actions are running, see run_as_admin_action().
	 *
	 * @var int
	 */
	private static int $admin_actions = 0;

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
	 * Send an email to a reader. Emails go out in the site's language, the language
	 * the email post is saved in, so the values filled in match the rest of the email.
	 *
	 * @param string   $type         Email config name.
	 * @param string   $to           Recipient's email address.
	 * @param callable $placeholders Returns the placeholders, called only when the email is on.
	 * @return bool Whether the email was sent.
	 */
	public static function send( string $type, string $to, callable $placeholders ): bool {
		if ( ! $to || ! Emails::can_send_email( $type ) ) {
			return false;
		}
		return (bool) Emails::send_email( $type, $to, $placeholders() );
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
	 * The site title, escaped for placeholder values that hold HTML.
	 *
	 * @return string
	 */
	public static function get_site_title(): string {
		return esc_html( get_bloginfo( 'name' ) );
	}

	/**
	 * A link to the site for the email footer. It carries the footer's text color
	 * inline, as the email's stylesheet colors every link with the primary color,
	 * which is also the footer's background.
	 *
	 * @return string HTML.
	 */
	public static function get_footer_site_link(): string {
		return sprintf(
			'<a href="%1$s" style="color:%2$s !important">%1$s</a>',
			esc_url( get_bloginfo( 'wpurl' ) ),
			esc_attr( newspack_get_theme_colors()['primary_text_color'] )
		);
	}

	/**
	 * Why the reader got an email about a subscription or recurring donation, with a
	 * link to the site.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return string HTML.
	 */
	public static function get_footer_note( $subscription ): string {
		$link = self::get_footer_site_link();
		if ( self::is_donation( $subscription ) ) {
			/* translators: %s: link to site url. */
			return sprintf( __( 'You received this email about your donation to %s.', 'newspack-plugin' ), $link );
		}
		/* translators: %s: link to site url. */
		return sprintf( __( 'You received this email about your subscription to %s.', 'newspack-plugin' ), $link );
	}

	/**
	 * Placeholder description for the footer note, for the email editor.
	 *
	 * @return array
	 */
	public static function get_footer_note_placeholder(): array {
		return [
			'label'    => __( 'why the reader got the email, with a link to the site', 'newspack-plugin' ),
			'template' => '*FOOTER_NOTE*',
		];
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
	 * Whether a change is being made by hand in wp-admin, or by an admin through
	 * run_as_admin_action(), rather than by the reader, a payment gateway or a
	 * scheduled job.
	 *
	 * @return bool
	 */
	public static function is_admin_action(): bool {
		if ( self::$admin_actions > 0 ) {
			return true;
		}
		return is_admin()
			&& ! wp_doing_ajax()
			&& ! wp_doing_cron()
			&& current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Run a change an admin makes outside wp-admin, such as a renewal charge from the
	 * Subscribers wizard, so the emails it sets off treat it as an admin action.
	 *
	 * @param callable $callback The change.
	 * @return mixed What the callback returns.
	 */
	public static function run_as_admin_action( callable $callback ) {
		++self::$admin_actions;
		try {
			return $callback();
		} finally {
			--self::$admin_actions;
		}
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

		$site_title  = self::get_site_title();
		$end_date    = wp_date( $date_format, strtotime( '+7 days' ) );
		$next_date   = wp_date( $date_format, strtotime( '+30 days' ) );
		$retry_date  = wp_date( $date_format, strtotime( '+2 days' ) );
		$site_link   = self::get_footer_site_link();

		$substitutions['html'] = array_merge(
			(array) ( $substitutions['html'] ?? [] ),
			[
				'*RECURRING_TYPE*'    => __( 'subscription', 'newspack-plugin' ),
				'*END_DATE*'          => $end_date,
				'*NEXT_PAYMENT_DATE*' => $next_date,
				'*STATEMENT_YEAR*'    => $last_year,
				/* translators: %s: end date. */
				'*ENDING_TITLE*'      => sprintf( __( 'Your subscription ends on %s', 'newspack-plugin' ), $end_date ),
				'*RESTARTED_TITLE*'   => __( 'Your subscription will continue', 'newspack-plugin' ),
				/* translators: %s: date of the next payment attempt. */
				'*FAILED_NEXT_STEP*'  => sprintf( __( "We'll try again on %s.", 'newspack-plugin' ), $retry_date ) . ' ' . __( 'To keep your subscription going, update your payment details.', 'newspack-plugin' ),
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
				'*DONATION_TOTAL*'    => esc_html( '$300.00' ),
				/* translators: %s: site title. */
				'*ENDING_MESSAGE*'    => sprintf( __( "You canceled your subscription to %s. You'll keep your access until then.", 'newspack-plugin' ), $site_title ),
				/* translators: 1: site title. 2: next payment date. */
				'*RESTARTED_MESSAGE*' => sprintf( __( 'Your subscription to %1$s is no longer set to end. Your next payment is on %2$s.', 'newspack-plugin' ), $site_title, esc_html( $next_date ) ),
				/* translators: 1: payment amount. 2: site title. */
				'*FAILED_MESSAGE*'    => sprintf( __( "We couldn't take %1\$s for your subscription to %2\$s. This often happens when a card has expired.", 'newspack-plugin' ), esc_html( '$25.00' ), $site_title ),
				/* translators: %s: link to site url. */
				'*FOOTER_NOTE*'       => sprintf( __( 'You received this email about your subscription to %s.', 'newspack-plugin' ), $site_link ),
			]
		);
		return $substitutions;
	}
}
Reader_Lifecycle_Emails::init();
