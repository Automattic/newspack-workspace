<?php
/**
 * My Account Overview: a summary of the reader's account on the My Account root URL.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether My Account opens on the Overview, and builds its cards.
 */
final class My_Account_Overview {
	/**
	 * The Reader Activation setting that turns the Overview on. Off unless saved on.
	 */
	const SETTING = 'my_account_overview';

	/**
	 * Per-request memo of the account menu, by reader.
	 *
	 * @var array<int, string[]>
	 */
	private static array $menu_cache = [];

	/**
	 * Initialize hooks.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init(): void {
		\add_filter( 'sanitize_option_' . Reader_Activation::OPTIONS_PREFIX . self::SETTING, [ __CLASS__, 'sanitize' ] );
	}

	/**
	 * Clear the per-request memo.
	 */
	public static function reset_cache(): void {
		self::$menu_cache = [];
	}

	/**
	 * The signed-in reader's account menu, built once a request.
	 *
	 * @return string[] Labels, keyed by endpoint.
	 */
	private static function get_menu(): array {
		$user_id = \get_current_user_id();
		if ( ! isset( self::$menu_cache[ $user_id ] ) ) {
			self::$menu_cache[ $user_id ] = (array) \wc_get_account_menu_items();
		}
		return self::$menu_cache[ $user_id ];
	}

	/**
	 * Store the setting as 1 or 0.
	 *
	 * @param mixed $value Submitted value.
	 * @return int
	 */
	public static function sanitize( mixed $value ): int {
		return \rest_sanitize_boolean( $value ) ? 1 : 0;
	}

	/**
	 * Whether the publisher turned the Overview on, on a site whose My Account can show it.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return version_compare( WooCommerce_My_Account::get_version(), '1.0.0', '>=' )
			&& (bool) Reader_Activation::get_setting( self::SETTING );
	}

	/**
	 * Whether the signed-in reader opens My Account on the Overview. Readers who haven't
	 * verified their account only see Account settings, so they never do, and neither
	 * does anyone on a site that took the Overview out of the menu.
	 *
	 * @return bool
	 */
	public static function is_shown_to_current_reader(): bool {
		return self::is_enabled()
			&& \is_user_logged_in()
			&& WooCommerce_My_Account::is_user_verified()
			&& isset( self::get_menu()['dashboard'] );
	}

	/**
	 * Whether the current request is the My Account root URL, which WooCommerce calls the dashboard.
	 *
	 * @return bool
	 */
	public static function is_root(): bool {
		if ( ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return false;
		}
		global $wp;
		$query_vars = (array) ( $wp->query_vars ?? [] );
		return isset( $query_vars['page'] ) || empty( $query_vars );
	}

	/**
	 * Whether the current request shows the Overview.
	 *
	 * @return bool
	 */
	public static function is_current_page(): bool {
		return self::is_shown_to_current_reader() && self::is_root();
	}

	/**
	 * The Overview's cards for a reader: their subscriptions, then their donations, across
	 * the page, then newsletters and the account side by side. Each card follows the
	 * reader's menu, so it never leads to a page they can't open.
	 *
	 * @param int $user_id The reader.
	 * @return array[] {
	 *     @type string           $key          What the card is for: `subscription`, `donation`, `newsletters` or `account`.
	 *     @type bool             $wide         Whether the card goes across the page, as the Subscriptions and Donations pages show them.
	 *     @type \WC_Subscription $subscription The subscription or recurring donation a wide card is for, if any.
	 *     @type string           $title        Card title, escaped.
	 *     @type string   $badge   Optional badge label, such as the group label.
	 *     @type string[] $lines   Lines under the title, escaped.
	 *     @type array[]  $actions Links, each with `url` and `label`.
	 * }
	 */
	public static function get_cards( int $user_id ): array {
		$menu  = self::get_menu();
		$cards = [];
		if ( isset( $menu['subscriptions'] ) ) {
			$cards = array_merge( $cards, self::get_subscription_cards( $user_id, (string) $menu['subscriptions'] ) );
		}
		$donations_endpoint = My_Account_Donations::get_host_endpoint();
		if ( isset( $menu[ $donations_endpoint ] ) && ( My_Account_Donations::user_has_donations( $user_id ) || My_Account_Donations::is_hosted_by_integration() ) ) {
			$cards = array_merge( $cards, self::get_donation_cards( $user_id, $donations_endpoint, (string) $menu[ $donations_endpoint ] ) );
		}
		if ( isset( $menu['newsletters'] ) ) {
			$cards[] = [
				'key'     => 'newsletters',
				'title'   => \esc_html( $menu['newsletters'] ),
				'lines'   => [
					sprintf(
						/* translators: %s: the site's name. */
						\esc_html__( 'Add or remove emails from %s.', 'newspack-plugin' ),
						'<span class="newspack-my-account__overview-nowrap">' . \esc_html( \wp_specialchars_decode( \get_bloginfo( 'name' ), ENT_QUOTES ) ) . '</span>'
					),
				],
				'actions' => [
					[
						'url'   => \wc_get_account_endpoint_url( 'newsletters' ),
						'label' => __( 'Choose newsletters', 'newspack-plugin' ),
					],
				],
			];
		}
		$cards[] = self::get_account_card( $user_id );
		return $cards;
	}

	/**
	 * A card for each subscription in progress, or one card leading to the Subscriptions
	 * page when the reader has none, such as for access from a one-time purchase.
	 *
	 * @param int    $user_id    The reader.
	 * @param string $menu_label What the menu calls the Subscriptions page.
	 * @return array[]
	 */
	private static function get_subscription_cards( int $user_id, string $menu_label ): array {
		$listed  = My_Account_Subscriptions::get_listed_subscriptions( $user_id );
		$split   = My_Account_Gift_Subscriptions::split( $listed, $user_id );
		$current = $split['current'];
		$waiting = $split['waiting'];
		if ( empty( $current ) && empty( $waiting ) ) {
			return [
				[
					'key'     => 'subscription',
					'wide'    => true,
					'title'   => \esc_html( $menu_label ),
					'lines'   => [],
					'actions' => [
						[
							'url'   => \wc_get_account_endpoint_url( 'subscriptions' ),
							'label' => __( 'View subscriptions', 'newspack-plugin' ),
						],
					],
				],
			];
		}
		$cards        = array_map( [ __CLASS__, 'get_waiting_gift_card' ], $waiting );
		$gifts_listed = false;
		foreach ( $current as $subscription ) {
			if ( Gift_Subscriptions::is_recipient( $subscription, $user_id ) ) {
				$cards[] = self::get_received_gift_card( $subscription );
				continue;
			}
			$name  = My_Account_Subscriptions::get_name( $subscription, $user_id );
			$lines = self::get_billing_lines(
				$subscription,
				$user_id,
				/* translators: %s: date of the next payment */
				__( 'Next payment: %s', 'newspack-plugin' )
			);
			$gifts = $gifts_listed ? '' : self::get_gift_articles_line( $user_id, $subscription );
			if ( $gifts ) {
				$lines[]      = \esc_html( $gifts );
				$gifts_listed = true;
			}
			$is_group = Group_Subscription::is_group_subscription( $subscription );
			$lines[]  = Group_Subscription_MyAccount::get_group_line( $subscription, $user_id );
			$cards[]  = [
				'key'          => 'subscription',
				'wide'         => true,
				'subscription' => $subscription,
				'title'        => \esc_html( $name ),
				'badge'        => $is_group ? Group_Subscription::get_label( 'singular' ) : '',
				'lines'        => array_values( array_filter( $lines ) ),
				'actions'      => [
					[
						'url'   => $subscription->get_view_order_url(),
						'label' => My_Account_Subscriptions::get_card_action_label( $subscription, $user_id ),
					],
				],
			];
		}
		return $cards;
	}

	/**
	 * A card for a gift waiting for the reader to start it, which leads to the gift's page,
	 * where they start it.
	 *
	 * @param \WC_Subscription $subscription The gift.
	 * @return array
	 */
	private static function get_waiting_gift_card( \WC_Subscription $subscription ): array {
		return [
			'key'           => 'subscription',
			'wide'          => true,
			'subscription'  => $subscription,
			'title'         => \esc_html( My_Account_Subscriptions::get_name( $subscription ) ),
			'badge'         => __( 'Gift', 'newspack-plugin' ),
			'badge_variant' => 'outline',
			'status'        => 'sent',
			'status_label'  => Gift_Subscriptions::get_state_label( 'sent', false ),
			/* translators: %s: name of the reader who gave the gift. */
			'lines'         => [ \esc_html( sprintf( __( 'From %s', 'newspack-plugin' ), Gift_Subscriptions::get_giver_name( $subscription ) ) ) ],
			'actions'       => [
				[
					'url'   => $subscription->get_view_order_url(),
					'label' => __( 'View gift', 'newspack-plugin' ),
				],
			],
		];
	}

	/**
	 * A card for a gift the reader received, as the Subscriptions page shows it: who it is
	 * from and when it ends, with no billing.
	 *
	 * @param \WC_Subscription $subscription The gift.
	 * @return array
	 */
	private static function get_received_gift_card( \WC_Subscription $subscription ): array {
		/* translators: %s: name of the reader who gave the gift. */
		$lines = [ \esc_html( sprintf( __( 'From %s', 'newspack-plugin' ), Gift_Subscriptions::get_giver_name( $subscription ) ) ) ];
		$end   = (int) $subscription->get_time( 'end' );
		$state = Gift_Subscriptions::get_giver_state( $subscription );
		if ( $end ) {
			/* translators: %s: date the gift ends. */
			$lines[] = \esc_html( sprintf( __( 'Until %s', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $end ) ) );
		}
		return [
			'key'           => 'subscription',
			'wide'          => true,
			'subscription'  => $subscription,
			'title'         => \esc_html( My_Account_Subscriptions::get_name( $subscription ) ),
			'badge'         => __( 'Gift', 'newspack-plugin' ),
			'badge_variant' => 'outline',
			'status'        => $state,
			'status_label'  => Gift_Subscriptions::get_state_label( $state, false ),
			'lines'         => $lines,
			'notice'        => My_Account_Gift_Subscriptions::get_subscribe_offer_markup( $subscription, 'card' ),
			'actions'       => [
				[
					'url'   => $subscription->get_view_order_url(),
					'label' => __( 'View details', 'newspack-plugin' ),
				],
			],
		];
	}

	/**
	 * A card for each recurring donation in progress, as the Donations page shows it, the
	 * first with what the reader gave this year and a link to their statement. A reader
	 * with no recurring donation gets one card for their donations. Where an integration's
	 * page hosts donations, that card shows for every reader with the page in their menu,
	 * since they may have given through the integration.
	 *
	 * @param int    $user_id    The reader.
	 * @param string $endpoint   The endpoint of the page that lists donations.
	 * @param string $menu_label What the menu calls that page.
	 * @return array[]
	 */
	private static function get_donation_cards( int $user_id, string $endpoint, string $menu_label ): array {
		$recurring = My_Account_Donations::get_listed_donations( $user_id )['recurring'];
		$summary   = My_Account_Invoices::is_available() ? My_Account_Invoices::get_giving_summary( $user_id ) : null;
		$giving    = self::get_giving_line( $summary, ! empty( $recurring ) );
		if ( empty( $recurring ) ) {
			return [
				[
					'key'     => 'donation',
					'wide'    => true,
					'title'   => \esc_html( $menu_label ),
					'lines'   => array_filter( [ $giving ] ),
					'actions' => [
						[
							'url'   => \wc_get_account_endpoint_url( $endpoint ),
							'label' => __( 'View donations', 'newspack-plugin' ),
						],
					],
				],
			];
		}
		$cards = [];
		foreach ( array_values( $recurring ) as $index => $subscription ) {
			$title = My_Account_Subscriptions::hides_billing( $subscription, $user_id ) ? My_Account_Donations::get_frequency_label( $subscription ) : $subscription->get_formatted_order_total();
			$lines = self::get_billing_lines(
				$subscription,
				$user_id,
				/* translators: %s: date of the next donation */
				__( 'Next donation: %s', 'newspack-plugin' ),
				false
			);
			if ( 0 === $index && $giving ) {
				$lines[] = $giving;
			}
			$cards[] = [
				'key'          => 'donation',
				'wide'         => true,
				'subscription' => $subscription,
				'title'        => \wp_kses( $title, My_Account_Subscriptions::get_allowed_html() ),
				'lines'        => $lines,
				'actions'      => [
					[
						'url'   => $subscription->get_view_order_url(),
						'label' => __( 'Manage donation', 'newspack-plugin' ),
					],
				],
			];
		}
		return $cards;
	}

	/**
	 * What a subscription or recurring donation costs and when it next charges, ends or
	 * fell due. Readers who don't pay for it see neither its price nor its payments, only
	 * when it ends.
	 *
	 * @param \WC_Subscription $subscription      The subscription.
	 * @param int              $user_id           The reader.
	 * @param string           $next_payment_text Wording of the next payment line, with `%s` for its date.
	 * @param bool             $with_price        Whether to start with the price, which a donation card has as its title.
	 * @return string[] Escaped lines.
	 */
	private static function get_billing_lines( \WC_Subscription $subscription, int $user_id, string $next_payment_text, bool $with_price = true ): array {
		$lines = [];
		if ( ! My_Account_Subscriptions::hides_billing( $subscription, $user_id ) ) {
			if ( $with_price ) {
				$lines[] = \wp_kses( $subscription->get_formatted_order_total(), My_Account_Subscriptions::get_allowed_html() );
			}
			$payment = My_Account_Subscriptions::get_failed_payment( $subscription, $user_id );
			if ( $payment ) {
				/* translators: %s: date the unpaid renewal payment was due. */
				$lines[] = \esc_html( sprintf( __( 'Payment due: %s', 'newspack-plugin' ), My_Account_Donations::format_timestamp( (int) $payment['date'] ) ) );
			} elseif ( $subscription->has_status( 'active' ) && $subscription->get_time( 'next_payment' ) > 0 ) {
				$lines[] = \esc_html( sprintf( $next_payment_text, My_Account_Donations::format_timestamp( (int) $subscription->get_time( 'next_payment' ) ) ) );
			}
		}
		if ( $subscription->has_status( 'pending-cancel' ) && $subscription->get_time( 'end' ) > 0 ) {
			/* translators: %s: date the canceled subscription or donation ends */
			$lines[] = \esc_html( sprintf( __( 'Ends: %s', 'newspack-plugin' ), My_Account_Donations::format_timestamp( (int) $subscription->get_time( 'end' ) ) ) );
		}
		return $lines;
	}

	/**
	 * How many articles the reader can still gift this period, when the subscription
	 * comes with gifting. The allowance is the reader's, not the subscription's, so the
	 * Overview lists it once.
	 *
	 * @param int              $user_id      The reader.
	 * @param \WC_Subscription $subscription The subscription.
	 * @return string Plain text, or an empty string when the subscription has no gift articles.
	 */
	private static function get_gift_articles_line( int $user_id, \WC_Subscription $subscription ): string {
		if ( ! My_Account_Gift_Allowance::is_available( $user_id, $subscription ) ) {
			return '';
		}
		$remaining = (int) My_Account_Gift_Allowance::get_allowance( $user_id )['remaining'];
		$text      = match ( Content_Gifting::get_gifting_reset_interval() ) {
			/* translators: %s: number of articles the reader can still gift today. */
			'day'   => _n( '%s gift article left today', '%s gift articles left today', $remaining, 'newspack-plugin' ),
			/* translators: %s: number of articles the reader can still gift this week. */
			'week'  => _n( '%s gift article left this week', '%s gift articles left this week', $remaining, 'newspack-plugin' ),
			/* translators: %s: number of articles the reader can still gift this month. */
			default => _n( '%s gift article left this month', '%s gift articles left this month', $remaining, 'newspack-plugin' ),
		};
		return sprintf( $text, \number_format_i18n( $remaining ) );
	}

	/**
	 * What the reader gave this year, from the giving summary, so it matches their
	 * statement, with a link to their latest statement as the Donations page has it when
	 * the publisher offers statements. Without a recurring donation, a reader who gave
	 * nothing this year sees what they gave in all.
	 *
	 * @param array|null $summary       The giving summary, from My_Account_Invoices::get_giving_summary().
	 * @param bool       $has_recurring Whether the reader has a recurring donation in progress.
	 * @return string Escaped line, or an empty string.
	 */
	private static function get_giving_line( ?array $summary, bool $has_recurring ): string {
		if ( ! $summary ) {
			return '';
		}
		$total = self::get_giving_total( $summary, $has_recurring );
		if ( ! My_Account_Invoices::offers_statements() ) {
			return $total;
		}
		$year  = (string) $summary['statement_year'];
		$link  = sprintf(
			'<a href="%1$s" class="newspack-ui__link newspack-my-account__giving-summary-link" target="_blank" rel="noopener">%2$s <span class="screen-reader-text">%3$s</span></a>',
			\esc_url( My_Account_Invoices::get_statement_url( $year ) ),
			/* translators: %s: a year. */
			\esc_html( sprintf( __( 'View your %s statement', 'newspack-plugin' ), $year ) ),
			\esc_html__( '(opens in a new tab)', 'newspack-plugin' )
		);
		return $total ? $total . ' <span aria-hidden="true">&middot;</span> ' . $link : $link;
	}

	/**
	 * What the reader gave this year, or in all when they have no recurring donation and
	 * gave nothing this year.
	 *
	 * @param array $summary       The giving summary, from My_Account_Invoices::get_giving_summary().
	 * @param bool  $has_recurring Whether the reader has a recurring donation in progress.
	 * @return string Escaped text, or an empty string.
	 */
	private static function get_giving_total( array $summary, bool $has_recurring ): string {
		$this_year = $summary['this_year'];
		if ( empty( $this_year ) && (int) \wp_date( 'Y' ) === (int) $summary['statement_year'] ) {
			$this_year = $summary['all'];
		}
		$allowed = My_Account_Subscriptions::get_allowed_html();
		if ( ! empty( $this_year ) ) {
			return \wp_kses(
				/* translators: %s: the total given this year, one amount per currency. */
				sprintf( __( 'You\'ve given %s this year.', 'newspack-plugin' ), \wp_sprintf( '%l', My_Account_Invoices::format_totals( $this_year ) ) ),
				$allowed
			);
		}
		if ( $has_recurring ) {
			return '';
		}
		return \wp_kses(
			sprintf(
				/* translators: 1: the total given, one amount per currency. 2: the date of the first donation. */
				__( 'You\'ve given %1$s since %2$s.', 'newspack-plugin' ),
				\wp_sprintf( '%l', My_Account_Invoices::format_totals( $summary['all'] ) ),
				\esc_html( My_Account_Donations::format_timestamp( (int) $summary['since'] ) )
			),
			$allowed
		);
	}

	/**
	 * The account card: the reader's email address and how long they've been with the publication.
	 *
	 * @param int $user_id The reader.
	 * @return array
	 */
	private static function get_account_card( int $user_id ): array {
		$user  = \get_userdata( $user_id );
		$lines = [];
		if ( $user ) {
			$lines[] = '<span class="newspack-my-account__overview-email">' . \esc_html( $user->user_email ) . '</span>';
		}
		$since = self::get_since_line( $user_id );
		if ( $since ) {
			$lines[] = \esc_html( $since );
		}
		return [
			'key'     => 'account',
			'title'   => \esc_html__( 'Account', 'newspack-plugin' ),
			'lines'   => $lines,
			'actions' => [
				[
					'url'   => \wc_get_account_endpoint_url( 'edit-account' ),
					'label' => __( 'Edit account settings', 'newspack-plugin' ),
				],
			],
		];
	}

	/**
	 * Since when the reader has paid for a subscription, given, or had an account.
	 *
	 * @param int $user_id The reader.
	 * @return string Plain text, or an empty string.
	 */
	private static function get_since_line( int $user_id ): string {
		/* translators: Date format for when a reader started, as a month and year. See https://www.php.net/manual/datetime.format.php */
		$format     = _x( 'F Y', 'month and year', 'newspack-plugin' );
		$subscribed = self::get_first_subscription_payment( $user_id );
		if ( $subscribed ) {
			/* translators: %s: month and year the reader first paid for a subscription. */
			return sprintf( __( 'Subscriber since %s', 'newspack-plugin' ), \wp_date( $format, $subscribed ) );
		}
		$donations = My_Account_Invoices::get_statement_orders( $user_id );
		$first     = $donations ? My_Account_Invoices::get_payment_date( end( $donations ) ) : null;
		if ( $first ) {
			/* translators: %s: month and year of the reader's first donation. */
			return sprintf( __( 'Donor since %s', 'newspack-plugin' ), \wp_date( $format, $first->getTimestamp() ) );
		}
		$user       = \get_userdata( $user_id );
		$registered = $user ? strtotime( $user->user_registered . ' UTC' ) : false;
		if ( ! $registered ) {
			return '';
		}
		/* translators: %s: month and year the reader created their account. */
		return sprintf( __( 'Reader since %s', 'newspack-plugin' ), \wp_date( $format, $registered ) );
	}

	/**
	 * When the reader first paid for a subscription of their own: its paid parent order,
	 * else its earliest paid renewal or switch. Subscriptions someone else pays for, such
	 * as a group's or a gift, and checkouts never paid don't count.
	 *
	 * @param int $user_id The reader.
	 * @return int Timestamp, or 0.
	 */
	private static function get_first_subscription_payment( int $user_id ): int {
		$first = 0;
		foreach ( My_Account_Donations::get_user_subscriptions( $user_id )['subscriptions'] as $subscription ) {
			if ( (int) $subscription->get_customer_id() !== $user_id || My_Account_Subscriptions::hides_billing( $subscription, $user_id ) ) {
				continue;
			}
			$paid = self::get_earliest_payment( $subscription->get_related_orders( 'all', 'parent' ) );
			if ( ! $paid ) {
				$paid = self::get_earliest_payment( $subscription->get_related_orders( 'all', [ 'renewal', 'switch' ] ) );
			}
			if ( $paid && ( ! $first || $paid < $first ) ) {
				$first = $paid;
			}
		}
		return $first;
	}

	/**
	 * When the earliest of some orders was paid.
	 *
	 * @param array $orders Orders.
	 * @return int Timestamp, or 0 when none was paid.
	 */
	private static function get_earliest_payment( array $orders ): int {
		$earliest = 0;
		foreach ( $orders as $order ) {
			if ( ! $order instanceof \WC_Order || ! $order->has_status( \wc_get_is_paid_statuses() ) ) {
				continue;
			}
			$paid = My_Account_Invoices::get_payment_date( $order );
			if ( $paid && ( ! $earliest || $paid->getTimestamp() < $earliest ) ) {
				$earliest = $paid->getTimestamp();
			}
		}
		return $earliest;
	}
}
My_Account_Overview::init();
