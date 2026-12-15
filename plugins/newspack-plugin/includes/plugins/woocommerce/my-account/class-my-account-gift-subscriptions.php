<?php
/**
 * Gift subscriptions on the My Account Subscriptions page: gifts a reader gave,
 * gifts they received, and the way to give one.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * My Account gift subscriptions.
 */
final class My_Account_Gift_Subscriptions {
	const PICKER_ID           = 'gift-plan-picker';
	const SUBSCRIBE_QUERY_ARG = 'newspack_gift_subscribe';

	/**
	 * Split a reader's listed subscriptions into their own, the gifts they
	 * received and the gifts they gave.
	 *
	 * @param array $listed  Current and previous subscriptions, as My_Account_Subscriptions::get_page() returns them.
	 * @param int   $user_id Reader.
	 * @return array{current: \WC_Subscription[], previous: array<\WC_Subscription|array>, waiting: \WC_Subscription[], given: \WC_Subscription[]}
	 *         Previous keeps any ended one-time purchases the history holds.
	 */
	public static function split( array $listed, int $user_id ): array {
		$keep = function ( $subscription ) use ( $user_id ) {
			return ! $subscription instanceof \WC_Subscription || self::is_listed( $subscription, $user_id );
		};
		return [
			'current'  => array_values( array_filter( $listed['current'], $keep ) ),
			'previous' => array_values( array_filter( $listed['previous'], $keep ) ),
			'waiting'  => Gift_Subscriptions::get_waiting_gifts( $user_id ),
			'given'    => Gift_Subscriptions::get_given_gifts( $user_id ),
		];
	}

	/**
	 * Whether the Subscriptions page lists a subscription as one of the reader's: a gift
	 * they gave is listed apart, and one waiting for them to start it isn't theirs yet. A
	 * gift its giver canceled before it was opened never shows.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param int              $user_id      Reader.
	 * @return bool
	 */
	public static function is_listed( \WC_Subscription $subscription, int $user_id ): bool {
		return ! Gift_Subscriptions::is_giver( $subscription, $user_id ) && ! ( Gift_Subscriptions::is_recipient( $subscription, $user_id ) && ( $subscription->has_status( 'pending' ) || Gift_Subscriptions::is_canceled_by_giver( $subscription ) ) );
	}

	/**
	 * Whether the Subscriptions page lists exactly one subscription for the reader, a gift
	 * they received included, and nothing else beside it. It stays a list while gifts are
	 * on, so this, rather than whether it opens that subscription, says whether its menu
	 * item is named for one.
	 *
	 * @param int $user_id Reader.
	 * @return bool
	 */
	public static function lists_one_subscription( int $user_id ): bool {
		$listed = array_filter(
			My_Account_Donations::get_user_subscriptions( $user_id )['subscriptions'],
			fn( $subscription ) => self::is_listed( $subscription, $user_id )
		);
		if ( 1 !== count( $listed ) || My_Account_One_Time_Access::user_has_entries( $user_id ) || My_Account_Institution_Access::user_has_entries( $user_id ) ) {
			return false;
		}
		return ! Memberships::get_show_on_subscription_tab_setting() || empty( WooCommerce_My_Account::get_memberships_without_subs() );
	}

	/**
	 * The ended gift the Subscriptions page leads with when the reader has nothing
	 * current: the most recently ended subscription in the history, when it's a gift
	 * they received and can subscribe to as it ends. Ended one-time purchases are
	 * passed over.
	 *
	 * @param array $previous Previous subscriptions, and any ended one-time purchases, most recent first.
	 * @param int   $user_id  Reader.
	 * @return \WC_Subscription|null
	 */
	public static function get_lead_ended_gift( array $previous, int $user_id ): ?\WC_Subscription {
		foreach ( $previous as $row ) {
			if ( $row instanceof \WC_Subscription ) {
				return Gift_Subscriptions::get_subscribe_offer( $row, $user_id ) ? $row : null;
			}
		}
		return null;
	}

	/**
	 * Card for a gift the reader received.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	public static function render_received_card( \WC_Subscription $subscription ): void {
		$card = self::get_received_card( $subscription );
		My_Account_Subscriptions::render_card(
			[
				'subscription'  => $subscription,
				'title'         => $card['title'],
				'badge'         => $card['badge'],
				'badge_variant' => $card['badge_variant'],
				'status'        => $card['status'],
				'status_label'  => $card['status_label'],
				'meta'          => $card['lines'],
				'action_label'  => $card['action_label'],
				'notice'        => $card['notice'],
			]
		);
	}

	/**
	 * What a received gift's card shows, on the Subscriptions page and the Overview: when
	 * it ends, its state, and the offer to subscribe. A suspended gift leaves the status to
	 * the card, which shows it as it shows any on-hold subscription.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return array{title: string, badge: string, badge_variant: string, status: string, status_label: string, lines: string[], notice: string, action_label: string} Escaped title and lines.
	 */
	public static function get_received_card( \WC_Subscription $subscription ): array {
		$lines = [];
		$end   = (int) $subscription->get_time( 'end' );
		$state = Gift_Subscriptions::get_giver_state( $subscription );
		$until = 'ended' === $state && ! $end ? (int) $subscription->get_time( 'cancelled' ) : $end;
		if ( $until ) {
			$lines[] = esc_html(
				'ended' === $state
					/* translators: %s: date the gift ended. */
					? sprintf( __( 'Ended %s', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $until ) )
					/* translators: %s: date the gift ends. */
					: sprintf( __( 'Until %s', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $until ) )
			);
		}
		return [
			'title'         => esc_html( My_Account_Subscriptions::get_name( $subscription ) ),
			'badge'         => __( 'Gift', 'newspack-plugin' ),
			'badge_variant' => 'outline',
			'status'        => 'suspended' === $state ? '' : $state,
			'status_label'  => 'suspended' === $state ? '' : Gift_Subscriptions::get_state_label( $state, false ),
			'lines'         => $lines,
			'notice'        => self::get_subscribe_offer_markup( $subscription, 'card' ),
			'action_label'  => __( 'View details', 'newspack-plugin' ),
		];
	}

	/**
	 * A line and a Subscribe button for a recipient whose gift ends soon, or a warning with
	 * one once it has ended. The button opens the checkout for the gift's plan.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param string           $placement    `card` on the gift's card, `page` on its page.
	 * @return string Markup, or an empty string when there's nothing to offer.
	 */
	public static function get_subscribe_offer_markup( \WC_Subscription $subscription, string $placement = 'page' ): string {
		$offer = Gift_Subscriptions::get_subscribe_offer( $subscription, \get_current_user_id() );
		if ( ! $offer ) {
			return '';
		}
		$date     = My_Account_Donations::format_timestamp( $offer['end'] );
		$discount = $offer['coupon'] ? Gift_Subscriptions::get_offer_label( $offer['coupon'] ) : '';
		if ( '' !== $discount ) {
			$message = $offer['ended']
				/* translators: 1: date the gift ended, 2: discount, such as "20% off your first payment". */
				? sprintf( __( 'Your gift ended on %1$s. Subscribe to keep reading and get %2$s.', 'newspack-plugin' ), $date, $discount )
				/* translators: 1: date the gift ends, 2: discount, such as "20% off your first payment". */
				: sprintf( __( 'Your gift ends on %1$s. Subscribe to keep reading and get %2$s.', 'newspack-plugin' ), $date, $discount );
		} else {
			$message = $offer['ended']
				/* translators: %s: date the gift ended. */
				? sprintf( __( 'Your gift ended on %s. Subscribe to keep reading.', 'newspack-plugin' ), $date )
				/* translators: %s: date the gift ends. */
				: sprintf( __( 'Your gift ends on %s. Subscribe to keep reading.', 'newspack-plugin' ), $date );
		}
		$label = __( 'Subscribe', 'newspack-plugin' );
		ob_start();
		My_Account_Subscriptions::print_notice(
			$offer['ended'] ? 'warning' : 'info',
			$message,
			[
				[
					'url'        => Gift_Subscriptions::get_subscribe_url( $offer['product'], $offer['coupon'] ),
					'label'      => $label,
					'action'     => 'newspack-my-account__gift-subscribe',
					'primary'    => true,
					'context'    => wp_strip_all_tags( $offer['product']->get_name() ),
					'attributes' => [ 'data-title' => $label ],
				],
			],
			$placement
		);
		return trim( (string) ob_get_clean() );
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
		<div class="newspack-ui__box newspack-my-account__gift-callout">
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
	 * For the giver who hands a gift over themselves: the link to give, a button that
	 * copies it, and one that has the gift emailed instead. A read-only field shows the
	 * link when the browser can't copy it.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	public static function render_gift_link_callout( \WC_Subscription $subscription ): void {
		$link = Gift_Subscriptions::get_gift_link( $subscription );
		if ( '' === $link ) {
			return;
		}
		ob_start();
		?>
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-2 newspack-my-account__gift-link">
			<button
				type="button"
				class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--small newspack-ui__button--medium-on-mobile"
				data-newspack-gift-link="<?php echo esc_url( $link ); ?>"
				data-copied-text="<?php esc_attr_e( 'Link copied.', 'newspack-plugin' ); ?>"
				data-copy-failed-text="<?php esc_attr_e( 'We couldn’t copy the link. Copy it from the box below.', 'newspack-plugin' ); ?>"
			><?php esc_html_e( 'Copy gift link', 'newspack-plugin' ); ?></button>
			<?php echo self::get_button( __( 'Send by email instead', 'newspack-plugin' ), 'ghost', [ 'data-newspack-gift-modal' => 'send-gift-email-' . $subscription->get_id() ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped as it was built. ?>
			<div class="newspack-my-account__gift-link-fallback" hidden><input type="text" readonly aria-label="<?php esc_attr_e( 'Gift link', 'newspack-plugin' ); ?>"></div>
		</div>
		<?php
		self::render_callout(
			'',
			sprintf(
				/* translators: 1: first name of the person the gift is for, 2: their email address. */
				__( 'Give %1$s this link. They’ll sign in with %2$s to start their gift.', 'newspack-plugin' ),
				Gift_Subscriptions::get_recipient_first_name( $subscription ),
				Gift_Subscriptions::get_gift_email( $subscription )
			),
			(string) ob_get_clean()
		);
		Newspack_UI::generate_modal(
			[
				'id'              => 'send-gift-email-' . $subscription->get_id(),
				'title'           => __( 'Send the gift by email?', 'newspack-plugin' ),
				'content'         => '<p>' . esc_html(
					sprintf(
						/* translators: %s: email address the gift is for. */
						__( 'We’ll email %s a link to their gift now. The link you copied will stop working.', 'newspack-plugin' ),
						Gift_Subscriptions::get_gift_email( $subscription )
					)
				) . '</p>' . self::get_giver_action_fields( $subscription, 'send-now' ),
				'content_is_safe' => true,
				'form'            => 'post',
				'form_action'     => $subscription->get_view_order_url(),
				'actions'         => [
					'confirm' => [
						'label' => __( 'Send email', 'newspack-plugin' ),
						'type'  => 'primary',
					],
					'cancel'  => [
						'label'  => __( 'Keep the link', 'newspack-plugin' ),
						'type'   => 'outline',
						'action' => 'close',
					],
				],
			]
		);
	}

	/**
	 * Hidden fields of a giver's form on a gift's page.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param string           $action       Action.
	 * @return string
	 */
	public static function get_giver_action_fields( \WC_Subscription $subscription, string $action ): string {
		return sprintf(
			'<input type="hidden" name="%1$s" value="%2$s"><input type="hidden" name="subscription_id" value="%3$s"><input type="hidden" name="_wpnonce" value="%4$s">',
			esc_attr( Gift_Subscriptions::FORM_ACTION_FIELD ),
			esc_attr( $action ),
			esc_attr( $subscription->get_id() ),
			esc_attr( wp_create_nonce( Gift_Subscriptions::FORM_ACTION_FIELD . '_' . $action . '_' . $subscription->get_id() ) )
		);
	}

	/**
	 * The giver's menu on an unopened gift's page: change the address it goes to, or cancel it.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	public static function render_giver_menu( \WC_Subscription $subscription ): void {
		$id = $subscription->get_id();
		?>
		<div class="newspack-ui__dropdown newspack-my-account__subscription--actions-dropdown">
			<button class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--small newspack-ui__button--medium-on-mobile newspack-ui__dropdown__toggle" aria-expanded="false" aria-label="<?php esc_attr_e( 'Manage gift', 'newspack-plugin' ); ?>">
				<?php esc_html_e( 'Manage', 'newspack-plugin' ); ?>
				<?php Newspack_UI_Icons::print_svg( 'chevronDownSmall' ); ?>
			</button>
			<div class="newspack-ui__dropdown__content">
				<ul>
					<li><button type="button" class="newspack-ui__button newspack-ui__button--ghost" aria-haspopup="dialog" data-newspack-gift-modal="change-gift-email-<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Change email address', 'newspack-plugin' ); ?></button></li>
					<li><button type="button" class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--destructive" aria-haspopup="dialog" data-newspack-gift-modal="cancel-gift-<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Cancel gift', 'newspack-plugin' ); ?></button></li>
				</ul>
			</div>
		</div>
		<?php
	}

	/**
	 * The dialogs behind the giver's menu: one asks for the new address, the other confirms
	 * canceling the gift and says what happens to the payment.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	public static function render_giver_dialogs( \WC_Subscription $subscription ): void {
		$id        = $subscription->get_id();
		$recipient = Gift_Subscriptions::get_recipient_first_name( $subscription );
		$delivery  = Gift_Subscriptions::get_delivery( $subscription );
		$send_at   = Gift_Subscriptions::get_send_at( $subscription );
		if ( Gift_Subscriptions::DELIVERY_SELF === $delivery ) {
			$change_text = __( 'You’ll get a new link to give them. The link you copied will stop working.', 'newspack-plugin' );
		} elseif ( $send_at ) {
			/* translators: %s: date the gift is emailed. */
			$change_text = sprintf( __( 'We’ll email the new address on %s.', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $send_at ) );
		} else {
			/* translators: %s: email address the gift was sent to. */
			$change_text = sprintf( __( 'We’ll email the gift to the new address. The link we sent to %s will stop working.', 'newspack-plugin' ), Gift_Subscriptions::get_gift_email( $subscription ) );
		}
		$field_id = 'newspack-my-account__gift-new-email-' . $id;
		ob_start();
		?>
		<p><?php echo esc_html( $change_text ); ?></p>
		<p>
			<label for="<?php echo esc_attr( $field_id ); ?>"><?php esc_html_e( 'New email address', 'newspack-plugin' ); ?></label>
			<input type="email" id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( Gift_Subscriptions::FIELD_NEW_EMAIL ); ?>" autocomplete="off" required>
		</p>
		<?php
		echo self::get_giver_action_fields( $subscription, 'change-recipient' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped as it was built.
		Newspack_UI::generate_modal(
			[
				'id'              => 'change-gift-email-' . $id,
				'title'           => __( 'Change email address', 'newspack-plugin' ),
				'content'         => ob_get_clean(),
				'content_is_safe' => true,
				'form'            => 'post',
				'form_action'     => $subscription->get_view_order_url(),
				'actions'         => [
					'confirm' => [
						'label' => __( 'Change email address', 'newspack-plugin' ),
						'type'  => 'primary',
					],
					'cancel'  => [
						'label'  => __( 'Keep current address', 'newspack-plugin' ),
						'type'   => 'outline',
						'action' => 'close',
					],
				],
			]
		);

		if ( Gift_Subscriptions::get_refundable_amount( $subscription ) <= 0 ) {
			/* translators: %s: first name of the person the gift is for. */
			$cancel_text = sprintf( __( '%s won’t be able to start it.', 'newspack-plugin' ), $recipient );
		} else {
			/* translators: %s: first name of the person the gift is for. */
			$cancel_text = sprintf( __( '%s won’t be able to start it. We’ll refund your payment.', 'newspack-plugin' ), $recipient );
		}
		Newspack_UI::generate_modal(
			[
				'id'              => 'cancel-gift-' . $id,
				'title'           => __( 'Cancel this gift?', 'newspack-plugin' ),
				'content'         => '<p>' . esc_html( $cancel_text ) . '</p>' . self::get_giver_action_fields( $subscription, 'cancel' ),
				'content_is_safe' => true,
				'form'            => 'post',
				'form_action'     => $subscription->get_view_order_url(),
				'actions'         => [
					'confirm' => [
						'label' => __( 'Cancel gift', 'newspack-plugin' ),
						'type'  => 'destructive',
					],
					'cancel'  => [
						'label'  => __( 'Keep gift', 'newspack-plugin' ),
						'type'   => 'outline',
						'action' => 'close',
					],
				],
			]
		);
	}

	/**
	 * For the giver of a gift whose email waits for its date: when it goes out, and a button
	 * that sends it now.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	public static function render_scheduled_callout( \WC_Subscription $subscription ): void {
		$send_at = Gift_Subscriptions::get_send_at( $subscription );
		if ( ! $send_at ) {
			return;
		}
		$action = sprintf(
			'<form method="post" action="%1$s">%2$s<button type="submit" class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--small newspack-ui__button--medium-on-mobile">%3$s</button></form>',
			esc_url( $subscription->get_view_order_url() ),
			self::get_giver_action_fields( $subscription, 'send-now' ),
			esc_html__( 'Send now', 'newspack-plugin' )
		);
		self::render_callout(
			'',
			sprintf(
				/* translators: 1: first name of the person the gift is for, 2: date the gift is emailed. */
				__( 'We’ll email %1$s a link to their gift on %2$s.', 'newspack-plugin' ),
				Gift_Subscriptions::get_recipient_first_name( $subscription ),
				My_Account_Donations::format_timestamp( $send_at )
			),
			$action
		);
	}

	/**
	 * Markup of a button that opens a dialog.
	 *
	 * @param string $label   Label.
	 * @param string $variant Button variant.
	 * @param array  $attrs   Extra attributes.
	 * @return string
	 */
	private static function get_button( string $label, string $variant, array $attrs = [] ): string {
		$attributes = '';
		foreach ( $attrs as $name => $value ) {
			$attributes .= ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}
		return '<button type="button" class="newspack-ui__button newspack-ui__button--' . esc_attr( $variant ) . ' newspack-ui__button--small newspack-ui__button--medium-on-mobile" aria-haspopup="dialog"' . $attributes . '>' . esc_html( $label ) . '</button>';
	}

	/**
	 * Whether a reader can give a subscription from My Account: they're signed in,
	 * gifts are on and the gift checkout is available. They don't need a subscription
	 * of their own.
	 *
	 * @param int $user_id Reader.
	 * @return bool
	 */
	public static function can_give( int $user_id ): bool {
		return $user_id && Gift_Subscriptions::is_enabled() && class_exists( '\Newspack_Blocks\Modal_Checkout' );
	}

	/**
	 * The way to give a subscription, with its plan picker, followed by the gifts the
	 * reader gave. With gifts off, a giver keeps a section of their own for the gifts
	 * they already gave.
	 *
	 * @param \WC_Subscription[] $given Gifts the reader gave.
	 */
	public static function render_give_section( array $given = [] ): void {
		$plans    = self::can_give( \get_current_user_id() ) ? Gift_Subscriptions::get_plans() : [];
		$can_give = ! empty( $plans['groups'] );
		if ( ! $can_give && empty( $given ) ) {
			return;
		}
		echo '<section class="newspack-my-account__subscriptions newspack-my-account__subscriptions--give">';
		if ( $can_give ) {
			\Newspack_Blocks\Modal_Checkout::enqueue_modal();
			echo '<h2>' . esc_html__( 'Give a subscription', 'newspack-plugin' ) . '</h2>';
			self::render_callout(
				'',
				Gift_Subscriptions::get_description_text(),
				self::get_button( __( 'Choose a plan', 'newspack-plugin' ), 'outline', [ 'data-newspack-gift-modal' => self::PICKER_ID ] )
			);
			self::render_given_table( $given, false );
			\add_action(
				'wp_footer',
				function () use ( $plans ) {
					self::render_plan_picker( $plans );
				}
			);
		} else {
			self::render_given_table( $given, true );
		}
		echo '</section>';
	}

	/**
	 * A modal to pick the plan to give, which opens the gift checkout for it.
	 *
	 * @param array $plans Plans as Gift_Subscriptions::get_plans() groups them.
	 */
	public static function render_plan_picker( array $plans ): void {
		$id          = self::PICKER_ID;
		$title       = Gift_Subscriptions::get_checkout_title();
		$description = __( 'Each plan shows how long the gift lasts.', 'newspack-plugin' );
		$groups      = $plans['groups'] ?? [];
		$frequencies = array_keys( $groups );
		?>
		<dialog id="newspack-my-account__<?php echo esc_attr( $id ); ?>" class="newspack-ui newspack-ui__modal-container" data-state="closed">
			<div class="newspack-ui__modal-container__overlay"></div>
			<div class="newspack-ui__modal newspack-ui__modal--small">
				<header class="newspack-ui__modal__header">
					<h2><?php echo esc_html( $title ); ?></h2>
					<button type="button" class="newspack-ui__button newspack-ui__button--icon newspack-ui__button--ghost newspack-ui__modal__close">
						<span class="screen-reader-text"><?php esc_html_e( 'Close', 'newspack-plugin' ); ?></span>
						<?php Newspack_UI_Icons::print_svg( 'close' ); ?>
					</button>
				</header>
				<div class="newspack-ui__modal__content">
					<p><?php echo esc_html( $description ); ?></p>
					<form class="newspack__subscription-tiers__form" target="newspack_modal_checkout_iframe" data-title="<?php echo esc_attr( $title ); ?>">
						<div class="newspack-ui__segmented-control">
							<?php
							if ( 'tabs' === ( $plans['layout'] ?? '' ) && 1 < count( $frequencies ) ) {
								Subscriptions_Tiers::render_frequency_control( $frequencies, $frequencies[0] );
							}
							?>
							<div class="newspack-ui__segmented-control__content">
								<?php foreach ( $groups as $frequency => $products ) : ?>
									<div class="newspack-ui__segmented-control__panel">
										<?php
										foreach ( $products as $index => $product ) {
											Subscriptions_Tiers::render_product_card( $product, selected: $frequency === $frequencies[0] && 0 === $index, price_html: Gift_Subscriptions::get_gift_price_label( $product ) );
										}
										?>
									</div>
								<?php endforeach; ?>
							</div>
						</div>
						<input type="hidden" name="newspack_checkout" value="1">
						<input type="hidden" name="modal_checkout" value="1">
						<input type="hidden" name="<?php echo esc_attr( Gift_Subscriptions::CART_ITEM_KEY ); ?>" value="1">
						<button type="submit" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide"><?php esc_html_e( 'Continue', 'newspack-plugin' ); ?></button>
					</form>
				</div>
			</div>
		</dialog>
		<?php
	}

	/**
	 * The gifts a reader gave, as a table. Under the give callout the table needs no
	 * heading of its own, so its name is only read out; on its own it keeps the heading.
	 *
	 * @param \WC_Subscription[] $given        Gifts.
	 * @param bool               $with_heading Whether to show a heading above the table.
	 */
	private static function render_given_table( array $given, bool $with_heading ): void {
		if ( empty( $given ) ) {
			return;
		}
		$label = __( 'Gifts you’ve given', 'newspack-plugin' );
		?>
		<?php if ( $with_heading ) : ?>
			<h2 id="newspack-my-account__gifts-given-heading"><?php echo esc_html( $label ); ?></h2>
		<?php endif; ?>
		<table class="my_account_orders woocommerce-orders-table shop_table shop_table_responsive woocommerce-orders-table--subscriptions woocommerce-orders-table--gifts"<?php echo $with_heading ? ' aria-labelledby="newspack-my-account__gifts-given-heading"' : ''; ?>>
			<?php if ( ! $with_heading ) : ?>
				<caption class="screen-reader-text"><?php echo esc_html( $label ); ?></caption>
			<?php endif; ?>
			<thead>
				<tr>
					<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-product-name"><span class="nobr"><?php esc_html_e( 'Recipient', 'newspack-plugin' ); ?></span></th>
					<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-plan"><span class="nobr"><?php esc_html_e( 'Plan', 'newspack-plugin' ); ?></span></th>
					<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-status"><span class="nobr"><?php esc_html_e( 'Status', 'newspack-plugin' ); ?></span></th>
					<th class="woocommerce-orders-table__header woocommerce-orders-table__header-order-date"><span class="nobr"><?php echo esc_html_x( 'Given', 'table heading', 'newspack-plugin' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $given as $subscription ) {
					self::render_given_row( $subscription );
				}
				?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * A gift's state as its giver sees it, as a status: an icon and a label. A gift not paid
	 * for yet takes the warning of the alert that asks the giver to pay for it.
	 *
	 * @param string $state State from Gift_Subscriptions::get_giver_state().
	 * @param string $label Label in place of the state's own.
	 */
	public static function render_giver_status( string $state, string $label = '' ): void {
		$icons = [
			'unpaid'    => Newspack_UI::get_notice_icons()['warning'],
			'sent'      => 'pending',
			'active'    => 'published',
			'suspended' => 'published',
			'canceled'  => 'notAllowed',
			'ended'     => 'notAllowed',
		];
		My_Account_UI_V1::print_status( Gift_Subscriptions::get_state_modifier( $state, true ), $icons[ $state ] ?? $icons['ended'], '' !== $label ? $label : Gift_Subscriptions::get_state_label( $state ) );
	}

	/**
	 * A row of the table of gifts a reader gave. It shows only whether the gift is
	 * paid for, unopened, opened or ended, and when an unopened gift is due to be sent.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	public static function render_given_row( \WC_Subscription $subscription ): void {
		$state     = Gift_Subscriptions::get_giver_state( $subscription );
		$recipient = html_entity_decode( Gift_Subscriptions::get_recipient_name( $subscription ), ENT_QUOTES, 'UTF-8' );
		$given_on  = My_Account_Donations::format_timestamp( (int) $subscription->get_time( 'date_created' ) );
		/* translators: %s: name or email of the person the gift is for. */
		$link_label = sprintf( __( 'View gift for %s', 'newspack-plugin' ), $recipient );
		?>
		<tr class="order woocommerce-orders-table__row woocommerce-orders-table__row--status-<?php echo esc_attr( 'suspended' === $state ? 'active' : $state ); ?>">
			<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-product-name" data-title="<?php esc_attr_e( 'Recipient', 'newspack-plugin' ); ?>">
				<a href="<?php echo esc_url( $subscription->get_view_order_url() ); ?>" aria-label="<?php echo esc_attr( $link_label ); ?>">
					<?php echo esc_html( $recipient ); ?>
					<?php Newspack_UI_Icons::print_svg( 'chevronRight' ); ?>
				</a>
			</td>
			<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-plan" data-title="<?php esc_attr_e( 'Plan', 'newspack-plugin' ); ?>">
				<?php echo esc_html( Gift_Subscriptions::get_title( $subscription ) ); ?>
			</td>
			<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-status" data-title="<?php esc_attr_e( 'Status', 'newspack-plugin' ); ?>">
				<?php
				$send_at = Gift_Subscriptions::get_send_at( $subscription );
				self::render_giver_status(
					$state,
					/* translators: %s: date the gift is emailed. */
					$send_at ? sprintf( __( 'Unopened, sends %s', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $send_at ) ) : ''
				);
				?>
			</td>
			<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-date<?php echo $given_on ? '' : ' newspack-my-account__cell--empty'; ?>" data-title="<?php echo esc_attr_x( 'Given', 'table heading', 'newspack-plugin' ); ?>">
				<?php echo esc_html( $given_on ); ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * A gift waiting for its recipient, who chooses when it starts.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	public static function render_waiting_callout( \WC_Subscription $subscription ): void {
		$modal_id = 'confirm-start-gift-' . $subscription->get_id();
		self::render_callout(
			/* translators: %s: name of the reader who gave the gift. */
			sprintf( __( 'A gift from %s is waiting', 'newspack-plugin' ), Gift_Subscriptions::get_giver_name( $subscription ) ),
			/* translators: %s: what the gift is, such as "1 month of Digital access". */
			sprintf( __( '%s. Start it whenever you like.', 'newspack-plugin' ), Gift_Subscriptions::get_description( $subscription ) ),
			self::get_button( __( 'Start gift', 'newspack-plugin' ), 'primary', [ 'data-newspack-gift-modal' => $modal_id ] )
		);
		$end = Gift_Subscriptions::get_end_time( $subscription, time() );
		ob_start();
		?>
		<p>
			<?php
			$end_date = My_Account_Donations::format_timestamp( $end );
			echo esc_html(
				Gift_Subscriptions::user_has_access( \get_current_user_id() )
					/* translators: %s: date the gift would end. */
					? sprintf( __( 'If you start it today, it ends on %s. Your other subscriptions aren’t affected.', 'newspack-plugin' ), $end_date )
					/* translators: %s: date the gift would end. */
					: sprintf( __( 'If you start it today, it ends on %s.', 'newspack-plugin' ), $end_date )
			);
			self::print_start_text( $subscription );
			?>
		</p>
		<input type="hidden" name="<?php echo esc_attr( Gift_Subscriptions::FORM_ACTION_FIELD ); ?>" value="start">
		<input type="hidden" name="subscription_id" value="<?php echo esc_attr( $subscription->get_id() ); ?>">
		<?php
		wp_nonce_field( Gift_Subscriptions::FORM_ACTION_FIELD . '_start_' . $subscription->get_id() );
		self::render_start_actions();
		Newspack_UI::generate_modal(
			[
				'id'          => $modal_id,
				'title'       => __( 'Start your gift now?', 'newspack-plugin' ),
				'content'     => ob_get_clean(),
				'form'        => 'post',
				'form_action' => \wc_get_account_endpoint_url( 'subscriptions' ),
			]
		);
	}

	/**
	 * What starting a group gift lets its recipient do, after the dialog's other sentences.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	private static function print_start_text( \WC_Subscription $subscription ): void {
		$text = Gift_Group_Subscriptions::get_start_text( $subscription );
		if ( '' !== $text ) {
			echo ' ' . esc_html( $text );
		}
	}

	/**
	 * The actions of a dialog that starts a gift: the button that starts it, and a link
	 * under it that closes the dialog, as other newspack-ui dialogs offer a way out.
	 */
	private static function render_start_actions(): void {
		?>
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3 newspack-ui__spacing-top--5">
			<button type="submit" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide"><?php esc_html_e( 'Start gift', 'newspack-plugin' ); ?></button>
			<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--justify-center">
				<button type="button" class="newspack-ui__link newspack-ui__modal__close"><?php esc_html_e( 'Not now', 'newspack-plugin' ); ?></button>
			</div>
		</div>
		<?php
	}

	/**
	 * The dialog the gift link shows a signed-out reader, over the homepage or
	 * on My Account. Its "Start gift" button signs in the account the gift
	 * created and starts the gift in one step (see Gift_Subscriptions::open_gift()),
	 * or sends a reader it can't sign in to sign in first. It takes a click, so a
	 * mail scanner that follows the link signs no one in and starts nothing.
	 * The form carries only the gift ID: its key stays in the gift link cookie.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	public static function render_open_dialog( \WC_Subscription $subscription ): void {
		echo '<div class="newspack-ui">';
		ob_start();
		?>
		<p>
			<?php
			/* translators: 1: what the gift is, such as "1 month of Digital access", 2: name of the reader who gave the gift, 3: date the gift would end. */
			echo esc_html( sprintf( __( 'It’s %1$s, from %2$s. If you start it today, it runs until %3$s.', 'newspack-plugin' ), Gift_Subscriptions::get_description( $subscription ), Gift_Subscriptions::get_giver_name( $subscription ), My_Account_Donations::format_timestamp( Gift_Subscriptions::get_end_time( $subscription, time() ) ) ) );
			self::print_start_text( $subscription );
			?>
		</p>
		<input type="hidden" name="action" value="<?php echo esc_attr( Gift_Subscriptions::OPEN_ACTION ); ?>">
		<input type="hidden" name="<?php echo esc_attr( Gift_Subscriptions::LINK_GIFT_ARG ); ?>" value="<?php echo esc_attr( $subscription->get_id() ); ?>">
		<?php
		self::render_start_actions();
		Newspack_UI::generate_modal(
			[
				'id'          => 'open-gift',
				'state'       => 'open',
				'title'       => __( 'Start your gift', 'newspack-plugin' ),
				'content'     => ob_get_clean(),
				'form'        => 'post',
				'form_action' => \admin_url( 'admin-post.php' ),
			]
		);
		echo '</div>';
	}
}
