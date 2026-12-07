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
	 * The Overview's cards for a reader: their subscriptions, then their donations, a card
	 * for their free account when they have no subscription, donation or access in
	 * progress, all across the page, then newsletters and the account side by side. Each
	 * card also follows the reader's menu, so it never leads to a page they can't open.
	 *
	 * @param int $user_id The reader.
	 * @return array[] {
	 *     @type string           $key          What the card is for: `subscription`, `donation`, `free`, `newsletters` or `account`.
	 *     @type bool             $wide         Whether the card goes across the page, as the Subscriptions and Donations pages show them.
	 *     @type \WC_Subscription $subscription The subscription or recurring donation a wide card is for, if any.
	 *     @type string           $title        Card title, escaped.
	 *     @type string   $badge   Optional badge label, such as the group label.
	 *     @type array    $status  Optional status badge: `modifier` and `label`.
	 *     @type string[] $lines   Lines under the title, escaped.
	 *     @type array[]  $actions Links, each with `url`, `label`, and optional `context` (screen reader text naming what it acts on); or `html`, escaped markup.
	 * }
	 */
	public static function get_cards( int $user_id ): array {
		$menu  = self::get_menu();
		$cards = [];
		if ( isset( $menu['subscriptions'] ) ) {
			$cards = array_merge( $cards, self::get_subscription_cards( $user_id, (string) $menu['subscriptions'] ) );
		}
		$donations_endpoint = My_Account_Donations::get_host_endpoint();
		if ( isset( $menu[ $donations_endpoint ] ) && My_Account_Donations::user_has_donations( $user_id ) ) {
			$cards = array_merge( $cards, self::get_donation_cards( $user_id, $donations_endpoint, (string) $menu[ $donations_endpoint ] ) );
		}
		if ( ! self::has_access_in_progress( $user_id ) ) {
			$cards[] = self::get_free_account_card( $user_id );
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
		return array_values(
			array_filter(
				$cards,
				fn( $card ) => ! empty( $card['lines'] ) || ! empty( $card['actions'] )
			)
		);
	}

	/**
	 * Whether the reader has a subscription or recurring donation in progress, or access
	 * from a one-time purchase or an institution.
	 *
	 * @param int $user_id The reader.
	 * @return bool
	 */
	private static function has_access_in_progress( int $user_id ): bool {
		$subscriptions = My_Account_Donations::get_user_subscriptions( $user_id );
		foreach ( array_merge( array_values( $subscriptions['subscriptions'] ), array_values( $subscriptions['donations'] ) ) as $subscription ) {
			if ( $subscription instanceof \WC_Subscription && $subscription->has_status( My_Account_Donations::LIVE_STATUSES ) ) {
				return true;
			}
		}
		return My_Account_One_Time_Access::user_has_entries( $user_id ) || My_Account_Institution_Access::user_has_entries( $user_id );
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
		$current = My_Account_Subscriptions::get_listed_subscriptions( $user_id )['current'];
		if ( empty( $current ) ) {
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
		$cards        = [];
		$gifts_listed = false;
		foreach ( $current as $subscription ) {
			$name  = My_Account_Subscriptions::get_name( $subscription );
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
			$cards[] = [
				'key'          => 'subscription',
				'wide'         => true,
				'subscription' => $subscription,
				'title'        => \esc_html( $name ),
				'badge'        => Group_Subscription::is_group_subscription( $subscription ) ? Group_Subscription::get_label( 'singular' ) : '',
				'status'       => self::get_status( $subscription ),
				'lines'        => $lines,
				'actions'      => [
					[
						'url'     => $subscription->get_view_order_url(),
						'label'   => __( 'Manage subscription', 'newspack-plugin' ),
						'context' => $name,
					],
				],
			];
		}
		return $cards;
	}

	/**
	 * A card for each recurring donation in progress, as the Donations page shows it, the
	 * first with what the reader gave this year and a link to their statement. A reader
	 * with no recurring donation gets one card for their donations.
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
				'status'       => self::get_status( $subscription ),
				'lines'        => $lines,
				'actions'      => [
					[
						'url'     => $subscription->get_view_order_url(),
						'label'   => __( 'Manage donation', 'newspack-plugin' ),
						'context' => \wp_strip_all_tags( $title ),
					],
				],
			];
		}
		return $cards;
	}

	/**
	 * The status badge of a subscription or recurring donation, as its card on the
	 * Subscriptions or Donations page shows it, so it always matches the payment alert.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @return array{modifier: string, label: string}
	 */
	private static function get_status( \WC_Subscription $subscription ): array {
		return [
			'modifier' => My_Account_UI_V1::get_subscription_status_modifier( $subscription ),
			'label'    => My_Account_UI_V1::get_subscription_status_label( $subscription ),
		];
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
	 * statement, with a link to their latest statement as the Donations page has it.
	 * Without a recurring donation, a reader who gave nothing this year sees what they
	 * gave in all.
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
				sprintf( __( 'You have given %s this year.', 'newspack-plugin' ), \wp_sprintf( '%l', My_Account_Invoices::format_totals( $this_year ) ) ),
				$allowed
			);
		}
		if ( $has_recurring ) {
			return '';
		}
		return \wp_kses(
			sprintf(
				/* translators: 1: the total given, one amount per currency. 2: the date of the first donation. */
				__( 'You have given %1$s since %2$s.', 'newspack-plugin' ),
				\wp_sprintf( '%l', My_Account_Invoices::format_totals( $summary['all'] ) ),
				\esc_html( My_Account_Donations::format_timestamp( (int) $summary['since'] ) )
			),
			$allowed
		);
	}

	/**
	 * The card for a registered reader with nothing paid: the free articles they have
	 * left, when the site meters articles, and the way to subscribe.
	 *
	 * @param int $user_id The reader.
	 * @return array
	 */
	private static function get_free_account_card( int $user_id ): array {
		$lines = [];
		$free  = self::get_free_articles_left( $user_id );
		if ( $free ) {
			$text = match ( $free['period'] ) {
				/* translators: %s: number of articles the reader can still read for free today. */
				'day'   => _n( '%s free article left today', '%s free articles left today', $free['remaining'], 'newspack-plugin' ),
				/* translators: %s: number of articles the reader can still read for free this week. */
				'week'  => _n( '%s free article left this week', '%s free articles left this week', $free['remaining'], 'newspack-plugin' ),
				/* translators: %s: number of articles the reader can still read for free this month. */
				default => _n( '%s free article left this month', '%s free articles left this month', $free['remaining'], 'newspack-plugin' ),
			};
			$lines[] = \esc_html( sprintf( $text, \number_format_i18n( $free['remaining'] ) ) );
		}
		$label   = __( 'See subscription options', 'newspack-plugin' );
		$actions = [];
		$product = self::get_subscribe_product();
		$button  = ! $product ? '' : Content_Gate::get_modal_checkout_button(
			$product,
			$label,
			'newspack-ui__button newspack-ui__button--ghost newspack-ui__button--small',
			Newspack_UI_Icons::get_svg( 'chevronRight' )
		);
		if ( $button ) {
			$actions[] = [ 'html' => $button ];
		} else {
			/**
			 * Filters where the Overview sends a registered reader with nothing paid to see
			 * the ways to subscribe, when the site has no primary subscription product a
			 * reader can buy.
			 *
			 * @param string $url     The URL, or an empty string to leave the link out.
			 * @param int    $user_id The reader.
			 */
			$url = (string) \apply_filters( 'newspack_my_account_overview_subscribe_url', '', $user_id );
			if ( $url ) {
				$actions[] = [
					'url'   => $url,
					'label' => $label,
				];
			}
		}
		return [
			'key'     => 'free',
			'wide'    => true,
			'title'   => \esc_html__( 'Free account', 'newspack-plugin' ),
			'lines'   => $lines,
			'actions' => $actions,
		];
	}

	/**
	 * The primary subscription product, when a reader can buy it: it still exists, is
	 * published and is purchasable.
	 *
	 * @return \WC_Product|null
	 */
	public static function get_subscribe_product(): ?\WC_Product {
		$product = Subscriptions_Tiers::get_primary_subscription_tier_product();
		if ( ! $product instanceof \WC_Product || 'publish' !== $product->get_status() || ! $product->is_purchasable() ) {
			return null;
		}
		return $product;
	}

	/**
	 * How many articles a registered reader can still read for free, when one site-wide
	 * allowance meters signed-in readers on a published gate.
	 *
	 * @param int $user_id The reader.
	 * @return array{remaining: int, period: string}|null
	 */
	public static function get_free_articles_left( int $user_id ): ?array {
		if ( ! Content_Gate::is_gating_active() || Memberships::is_active() || ! Site_Meter::has_adopted() ) {
			return null;
		}
		$shared_key = Site_Meter::get_shared_meter_key();
		$metered    = false;
		foreach ( Content_Gate::get_gates( Content_Gate::GATE_CPT, 'publish' ) as $gate ) {
			$gate_id = (int) ( $gate['id'] ?? 0 );
			if ( $gate_id && Metering::offers_metering( $gate_id, true ) && Metering::get_meter_key( $gate_id, true ) === $shared_key ) {
				$metered = true;
				break;
			}
		}
		if ( ! $metered ) {
			return null;
		}
		$settings = Site_Meter::get_settings();
		$data     = \get_user_meta( $user_id, Metering::METERING_META_KEY . '_' . $shared_key, true );
		$used     = is_array( $data ) && is_array( $data['content'] ?? null ) && (int) ( $data['expiration'] ?? 0 ) > time() ? count( $data['content'] ) : 0;
		return [
			'remaining' => max( 0, (int) $settings['registered_count'] - $used ),
			'period'    => (string) $settings['period'],
		];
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
	 * When the reader first paid for a subscription of their own. Subscriptions someone
	 * else pays for, such as a group's or a gift, and checkouts never paid don't count.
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
			foreach ( $subscription->get_related_orders( 'all', [ 'parent', 'renewal', 'switch' ] ) as $order ) {
				if ( ! $order instanceof \WC_Order || ! $order->has_status( \wc_get_is_paid_statuses() ) ) {
					continue;
				}
				$paid = My_Account_Invoices::get_payment_date( $order );
				if ( $paid && ( ! $first || $paid->getTimestamp() < $first ) ) {
					$first = $paid->getTimestamp();
				}
			}
		}
		return $first;
	}
}
My_Account_Overview::init();
