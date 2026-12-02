<?php
/**
 * Reminds a reader that a subscription or recurring donation they canceled is about to end.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Schedules the "Ending soon" email for a canceled subscription that still runs to
 * the end of its paid period, and drops it when the reader keeps the subscription
 * or its end date moves.
 *
 * WooCommerce Subscriptions has its own expiration reminder, which also goes out for
 * these subscriptions. It is held back for a canceled subscription when this email
 * went out for the same end date, or is scheduled and on, so the reader gets one
 * reminder. It still goes out when this email has nothing scheduled, such as for a
 * subscription canceled less than a week before it ends, and for a subscription that
 * ends because it was sold for a fixed term.
 *
 * Subscriptions canceled before this email existed get theirs scheduled once, in
 * batches, by a background job.
 */
final class Access_Ending_Email {
	const EMAIL_TYPE   = 'reader-revenue-access-ending';
	const ACTION_HOOK  = 'newspack_access_ending_email';
	const ACTION_GROUP = 'newspack';
	const SENT_META    = '_newspack_access_ending_email_sent';

	const BACKFILL_HOOK   = 'newspack_access_ending_email_backfill';
	const BACKFILL_OPTION = 'newspack_access_ending_email_backfilled';
	const BACKFILL_BATCH  = 100;

	/**
	 * Hook into WooCommerce Subscriptions.
	 */
	public static function init(): void {
		if ( ! WooCommerce_Subscriptions::is_enabled() ) {
			return;
		}
		add_filter( 'newspack_email_configs', [ __CLASS__, 'add_email_config' ] );
		add_filter( 'newspack_email_preview_substitutions', [ __CLASS__, 'add_preview_substitutions' ], 11, 2 );
		add_action( 'woocommerce_subscription_status_updated', [ __CLASS__, 'handle_status_updated' ], 10, 3 );
		add_action( 'woocommerce_subscription_date_updated', [ __CLASS__, 'handle_date_updated' ], 10, 2 );
		add_action( self::ACTION_HOOK, [ __CLASS__, 'send' ] );
		add_action( 'action_scheduler_init', [ __CLASS__, 'maybe_schedule_backfill' ] );
		add_action( self::BACKFILL_HOOK, [ __CLASS__, 'backfill' ] );
		add_filter( 'woocommerce_email_enabled_customer_notification_subscription_expiry', [ __CLASS__, 'maybe_disable_expiry_notification' ], 10, 2 );
		add_filter( 'newspack_action_scheduler_hook_labels', [ __CLASS__, 'register_hook_labels' ] );
	}

	/**
	 * Name the scheduled actions in the Action Scheduler list.
	 *
	 * @param array $labels Hook slug => label pairs.
	 * @return array
	 */
	public static function register_hook_labels( $labels ) {
		$labels[ self::ACTION_HOOK ]   = __( 'Ending Soon Reminder', 'newspack-plugin' );
		$labels[ self::BACKFILL_HOOK ] = __( 'Ending Soon Reminder Backfill', 'newspack-plugin' );
		return $labels;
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
			'label'                  => __( 'Ending soon reminder', 'newspack-plugin' ),
			'description'            => __( 'Email sent to the reader before a canceled subscription or recurring donation ends.', 'newspack-plugin' ),
			'trigger_description'    => __( 'Sent a week before a canceled subscription or recurring donation ends.', 'newspack-plugin' ),
			'template'               => dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-revenue-emails/access-ending.php',
			'editor_notice'          => __( 'This email is sent a week before a canceled subscription or recurring donation ends, with a link to keep it.', 'newspack-plugin' ),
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
						'label'    => __( 'the date it ends', 'newspack-plugin' ),
						'template' => '*END_DATE*',
					],
					[
						'label'    => __( 'the heading, worded for a subscription or a donation', 'newspack-plugin' ),
						'template' => '*ENDING_TITLE*',
					],
					[
						'label'    => __( 'what ending means for the reader, worded for a subscription or a donation', 'newspack-plugin' ),
						'template' => '*ENDING_MESSAGE*',
					],
					[
						'label'    => __( '"Keep subscription" or "Keep donation"', 'newspack-plugin' ),
						'template' => '*BUTTON_TEXT*',
					],
					[
						'label'    => __( 'link to the subscription or donation in My Account', 'newspack-plugin' ),
						'template' => '*SUBSCRIPTION_URL*',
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
		return Reader_Lifecycle_Emails::set_preview_button_text( $substitutions, $post_id, self::EMAIL_TYPE, __( 'Keep subscription', 'newspack-plugin' ) );
	}

	/**
	 * How many days before the end date the email goes out.
	 *
	 * @return int
	 */
	public static function get_days_before(): int {
		/**
		 * Filters how many days before a canceled subscription ends the reader is reminded.
		 *
		 * @param int $days Days before the end date. Default 7.
		 */
		return max( 1, (int) apply_filters( 'newspack_access_ending_email_days', 7 ) );
	}

	/**
	 * When the email for a subscription goes out, or 0 when it doesn't.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return int Unix timestamp.
	 */
	public static function get_send_time( $subscription ): int {
		if ( ! $subscription instanceof \WC_Subscription || ! $subscription->has_status( 'pending-cancel' ) ) {
			return 0;
		}
		$end = (int) $subscription->get_time( 'end' );
		if ( ! $end ) {
			return 0;
		}
		$send_time = $end - self::get_days_before() * DAY_IN_SECONDS;
		return $send_time > time() ? $send_time : 0;
	}

	/**
	 * Schedule, move or drop a subscription's email to match its status and end date.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return int The scheduled time, or 0 when nothing is scheduled.
	 */
	public static function reschedule( $subscription ): int {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! $subscription instanceof \WC_Subscription ) {
			return 0;
		}
		$args = [ (int) $subscription->get_id() ];
		as_unschedule_all_actions( self::ACTION_HOOK, $args, self::ACTION_GROUP );
		$send_time = self::get_send_time( $subscription );
		if ( $send_time ) {
			as_schedule_single_action( $send_time, self::ACTION_HOOK, $args, self::ACTION_GROUP );
		}
		return $send_time;
	}

	/**
	 * Whether a subscription's email is scheduled.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return bool
	 */
	public static function is_scheduled( $subscription ): bool {
		return function_exists( 'as_has_scheduled_action' )
			&& $subscription instanceof \WC_Subscription
			&& as_has_scheduled_action( self::ACTION_HOOK, [ (int) $subscription->get_id() ], self::ACTION_GROUP );
	}

	/**
	 * Queue the one-time pass that schedules the email for subscriptions canceled
	 * before it existed.
	 *
	 * @return bool Whether the pass was queued.
	 */
	public static function maybe_schedule_backfill(): bool {
		if ( get_option( self::BACKFILL_OPTION ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return false;
		}
		update_option( self::BACKFILL_OPTION, time(), true );
		as_enqueue_async_action( self::BACKFILL_HOOK, [ 0 ], self::ACTION_GROUP, true );
		return true;
	}

	/**
	 * Schedule the email for one batch of canceled subscriptions, then queue the next.
	 *
	 * @param int $offset How many canceled subscriptions earlier batches covered.
	 * @return int How many subscriptions the batch covered.
	 */
	public static function backfill( $offset = 0 ): int {
		if ( ! function_exists( 'wcs_get_subscriptions' ) ) {
			return 0;
		}
		$offset        = max( 0, (int) $offset );
		$subscriptions = (array) wcs_get_subscriptions(
			[
				'subscription_status'    => 'pending-cancel',
				'subscriptions_per_page' => self::BACKFILL_BATCH,
				'offset'                 => $offset,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
			]
		);
		if ( count( $subscriptions ) >= self::BACKFILL_BATCH && function_exists( 'as_enqueue_async_action' ) ) {
			// Not unique: Action Scheduler matches unique actions by hook and group alone, and this batch is still running.
			as_enqueue_async_action( self::BACKFILL_HOOK, [ $offset + self::BACKFILL_BATCH ], self::ACTION_GROUP );
		}
		foreach ( $subscriptions as $subscription ) {
			if ( ! self::is_scheduled( $subscription ) ) {
				self::reschedule( $subscription );
			}
		}
		return count( $subscriptions );
	}

	/**
	 * Schedule the email when a subscription is canceled to run to its end date, and
	 * drop it when it leaves that status, so a later cancellation gets its own reminder.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param string           $new_status   New status.
	 * @param string           $old_status   Previous status.
	 */
	public static function handle_status_updated( $subscription, $new_status, $old_status ): void {
		if ( 'pending-cancel' !== $new_status && 'pending-cancel' !== $old_status ) {
			return;
		}
		if ( 'pending-cancel' === $old_status && $subscription instanceof \WC_Subscription && $subscription->get_meta( self::SENT_META ) ) {
			$subscription->delete_meta_data( self::SENT_META );
			$subscription->save_meta_data();
		}
		self::reschedule( $subscription );
	}

	/**
	 * Move the email when a canceled subscription's end date changes.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param string           $date_type    Which date changed.
	 */
	public static function handle_date_updated( $subscription, $date_type ): void {
		if ( 'end' === $date_type && $subscription instanceof \WC_Subscription && $subscription->has_status( 'pending-cancel' ) ) {
			self::reschedule( $subscription );
		}
	}

	/**
	 * Send the email for a subscription, if it's still canceled and still ends on
	 * the date the reminder was for.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return bool Whether the email was sent.
	 */
	public static function send( $subscription_id ): bool {
		$subscription = function_exists( 'wcs_get_subscription' ) ? wcs_get_subscription( (int) $subscription_id ) : null;
		if ( ! $subscription instanceof \WC_Subscription || ! $subscription->has_status( 'pending-cancel' ) ) {
			return false;
		}
		$end = (int) $subscription->get_time( 'end' );
		if ( ! $end || $end <= time() || (int) $subscription->get_meta( self::SENT_META ) === $end ) {
			return false;
		}

		$subscription->update_meta_data( self::SENT_META, $end );
		$subscription->save_meta_data();

		$sent = Reader_Lifecycle_Emails::send(
			self::EMAIL_TYPE,
			Reader_Lifecycle_Emails::get_recipient( $subscription ),
			function () use ( $subscription, $end ) {
				$is_donation = Reader_Lifecycle_Emails::is_donation( $subscription );
				$end_date    = Reader_Lifecycle_Emails::format_date( $end );
				$site_title  = Reader_Lifecycle_Emails::get_site_title();
				if ( $is_donation ) {
					/* translators: %s: end date. */
					$title = sprintf( __( 'Your donation ends on %s', 'newspack-plugin' ), $end_date );
					/* translators: %s: site title. */
					$message = sprintf( __( "You canceled your donation to %s. We won't take any more payments.", 'newspack-plugin' ), $site_title );
				} else {
					/* translators: %s: end date. */
					$title = sprintf( __( 'Your subscription ends on %s', 'newspack-plugin' ), $end_date );
					/* translators: %s: site title. */
					$message = sprintf( __( "You canceled your subscription to %s. You'll keep your access until then.", 'newspack-plugin' ), $site_title );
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
						'template' => '*END_DATE*',
						'value'    => $end_date,
					],
					[
						'template' => '*ENDING_TITLE*',
						'value'    => $title,
					],
					[
						'template' => '*ENDING_MESSAGE*',
						'value'    => $message,
					],
					[
						'template' => '*BUTTON_TEXT*',
						'value'    => $is_donation ? __( 'Keep donation', 'newspack-plugin' ) : __( 'Keep subscription', 'newspack-plugin' ),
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

		if ( ! $sent ) {
			$subscription->delete_meta_data( self::SENT_META );
			$subscription->save_meta_data();
		}
		return $sent;
	}

	/**
	 * Hold back WooCommerce Subscriptions' expiration reminder for a canceled
	 * subscription this email covers: it went out for the same end date, or it is
	 * scheduled and on.
	 *
	 * @param bool                  $enabled      Whether the reminder is enabled.
	 * @param \WC_Subscription|null $subscription Subscription the reminder is for.
	 * @return bool
	 */
	public static function maybe_disable_expiry_notification( $enabled, $subscription = null ) {
		if ( ! $enabled || ! $subscription instanceof \WC_Subscription || ! $subscription->has_status( 'pending-cancel' ) ) {
			return $enabled;
		}
		$end = (int) $subscription->get_time( 'end' );
		if ( $end && (int) $subscription->get_meta( self::SENT_META ) === $end ) {
			return false;
		}
		if ( self::is_scheduled( $subscription ) && Emails::can_send_email( self::EMAIL_TYPE ) ) {
			return false;
		}
		return $enabled;
	}
}
