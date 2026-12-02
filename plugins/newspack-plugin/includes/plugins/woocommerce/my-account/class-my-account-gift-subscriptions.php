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
class My_Account_Gift_Subscriptions {
	const PICKER_ID         = 'gift-plan-picker';
	const PLANS_PICKER_ID   = 'subscribe-plan-picker';
	const ENDING_SOON_DAYS  = 7;
	const ENDING_SOON_YEARS = 14;

	/**
	 * Split a reader's listed subscriptions into their own, the gifts they
	 * received and the gifts they gave.
	 *
	 * @param array $listed  Current and previous subscriptions, as My_Account_Subscriptions::get_page() returns them.
	 * @param int   $user_id Reader.
	 * @return array{current: \WC_Subscription[], previous: \WC_Subscription[], waiting: \WC_Subscription[], given: \WC_Subscription[]}
	 */
	public static function split( array $listed, int $user_id ): array {
		$keep = function ( $subscription ) use ( $user_id ) {
			return ! Gift_Subscriptions::is_giver( $subscription, $user_id ) && ! ( Gift_Subscriptions::is_recipient( $subscription, $user_id ) && $subscription->has_status( 'pending' ) );
		};
		return [
			'current'  => array_values( array_filter( $listed['current'], $keep ) ),
			'previous' => array_values( array_filter( $listed['previous'], $keep ) ),
			'waiting'  => Gift_Subscriptions::get_waiting_gifts( $user_id ),
			'given'    => Gift_Subscriptions::get_given_gifts( $user_id ),
		];
	}

	/**
	 * Card for a gift the reader received.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	public static function render_received_card( \WC_Subscription $subscription ): void {
		$meta = [
			/* translators: %s: name of the reader who gave the gift. */
			esc_html( sprintf( __( 'From %s', 'newspack-plugin' ), Gift_Subscriptions::get_giver_name( $subscription ) ) ),
		];
		$end  = (int) $subscription->get_time( 'end' );
		if ( $end ) {
			/* translators: %s: date the gift ends. */
			$meta[] = esc_html( sprintf( __( 'Until %s', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $end ) ) );
		}
		My_Account_Subscriptions::render_card(
			[
				'subscription' => $subscription,
				'title'        => esc_html( My_Account_Subscriptions::get_name( $subscription ) ),
				'badge'        => __( 'Gift', 'newspack-plugin' ),
				'meta'         => $meta,
				'action_label' => __( 'View details', 'newspack-plugin' ),
			]
		);
	}

	/**
	 * Card for a gift the reader gave. It shows only whether the gift was sent,
	 * is active or has ended.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 */
	public static function render_given_card( \WC_Subscription $subscription ): void {
		$state = Gift_Subscriptions::get_giver_state( $subscription );
		/* translators: %s: name of the person the gift is for. */
		$meta = [ esc_html( sprintf( __( 'For %s', 'newspack-plugin' ), Gift_Subscriptions::get_recipient_name( $subscription ) ) ) ];
		if ( 'sent' === $state ) {
			$meta[] = esc_html( self::get_waiting_label( $subscription ) );
		}
		My_Account_Subscriptions::render_card(
			[
				'subscription' => $subscription,
				'title'        => esc_html( Gift_Subscriptions::get_title( $subscription ) ),
				'status'       => Gift_Subscriptions::get_state_status( $state ),
				'status_label' => Gift_Subscriptions::get_state_label( $state ),
				'meta'         => $meta,
				'action_label' => __( 'View gift', 'newspack-plugin' ),
			]
		);
	}

	/**
	 * "Waiting for Daniel to open it".
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string
	 */
	public static function get_waiting_label( \WC_Subscription $subscription ): string {
		/* translators: %s: first name of the person the gift is for. */
		return sprintf( __( 'Waiting for %s to open it', 'newspack-plugin' ), Gift_Subscriptions::get_recipient_first_name( $subscription ) );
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
		<div class="newspack-ui__box newspack-ui__box--large newspack-my-account__gift-callout">
			<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--vertical-below-mobile newspack-ui__stack--gap-4 newspack-ui__stack--align-center newspack-ui__stack--justify-between">
				<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1">
					<?php if ( $title ) : ?>
						<strong class="newspack-ui__font--bold"><?php echo esc_html( $title ); ?></strong>
					<?php endif; ?>
					<p class="newspack-my-account__subscription-card__meta newspack-ui__spacing-top--0 newspack-ui__spacing-bottom--0"><?php echo esc_html( $text ); ?></p>
				</div>
				<?php echo $action; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the callers. ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Markup of a button.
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
		return '<button type="button" class="newspack-ui__button newspack-ui__button--' . esc_attr( $variant ) . ' newspack-ui__button--medium-on-mobile"' . $attributes . '>' . esc_html( $label ) . '</button>';
	}

	/**
	 * The way to give a subscription, with its plan picker.
	 */
	public static function render_give_callout(): void {
		$plans = Gift_Subscriptions::get_plans();
		if ( ! Gift_Subscriptions::is_enabled() || empty( $plans ) || ! class_exists( '\Newspack_Blocks\Modal_Checkout' ) ) {
			return;
		}
		\Newspack_Blocks\Modal_Checkout::enqueue_modal();
		echo '<section class="newspack-my-account__subscriptions newspack-my-account__subscriptions--give">';
		self::render_callout(
			__( 'Give a subscription', 'newspack-plugin' ),
			__( 'Pay once for someone else’s subscription. It doesn’t renew.', 'newspack-plugin' ),
			self::get_button( __( 'Choose a plan', 'newspack-plugin' ), 'outline', [ 'data-newspack-gift-modal' => self::PICKER_ID ] )
		);
		echo '</section>';
		self::render_plan_picker(
			self::PICKER_ID,
			__( 'Give a subscription', 'newspack-plugin' ),
			__( 'The gift covers one billing period of the plan you pick. It starts when they open it, and it doesn’t renew.', 'newspack-plugin' ),
			$plans,
			true
		);
	}

	/**
	 * A modal to pick a plan, which opens the modal checkout for it.
	 *
	 * @param string $id          Modal ID.
	 * @param string $title       Title.
	 * @param string $description Text under the title.
	 * @param array  $plans       Products by billing frequency.
	 * @param bool   $gift        Whether the plan is bought as a gift.
	 */
	public static function render_plan_picker( string $id, string $title, string $description, array $plans, bool $gift ): void {
		$frequencies = array_keys( $plans );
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
					<?php if ( $description ) : ?>
						<p><?php echo esc_html( $description ); ?></p>
					<?php endif; ?>
					<form class="newspack__subscription-tiers__form" target="newspack_modal_checkout_iframe" data-title="<?php echo esc_attr( $title ); ?>">
						<div class="newspack-ui__segmented-control">
							<?php
							if ( 1 < count( $frequencies ) ) {
								Subscriptions_Tiers::render_frequency_control( $frequencies, $frequencies[0] );
							}
							?>
							<div class="newspack-ui__segmented-control__content">
								<?php foreach ( $plans as $frequency => $products ) : ?>
									<div class="newspack-ui__segmented-control__panel">
										<?php foreach ( $products as $index => $product ) : ?>
											<label class="newspack-ui__input-card">
												<input type="radio" name="product_id" value="<?php echo esc_attr( $product->get_id() ); ?>" <?php checked( $frequency === $frequencies[0] && 0 === $index ); ?>>
												<strong><?php echo esc_html( $product->get_name() ); ?></strong>
												<span class="newspack-ui__helper-text"><?php echo wp_kses_post( self::get_plan_price_label( $product, $gift ) ); ?></span>
											</label>
										<?php endforeach; ?>
									</div>
								<?php endforeach; ?>
							</div>
						</div>
						<input type="hidden" name="newspack_checkout" value="1">
						<input type="hidden" name="modal_checkout" value="1">
						<?php if ( $gift ) : ?>
							<input type="hidden" name="<?php echo esc_attr( Gift_Subscriptions::CART_ITEM_KEY ); ?>" value="1">
						<?php endif; ?>
						<button type="submit" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide"><?php esc_html_e( 'Continue', 'newspack-plugin' ); ?></button>
					</form>
				</div>
			</div>
		</dialog>
		<?php
	}

	/**
	 * Price line of a plan: "1 month for $8.00" for a gift, the recurring price otherwise.
	 *
	 * @param \WC_Product $product Product.
	 * @param bool        $gift    Whether the plan is bought as a gift.
	 * @return string
	 */
	private static function get_plan_price_label( $product, bool $gift ): string {
		$price = \wc_price( \wc_get_price_to_display( $product ) );
		if ( $gift ) {
			/* translators: 1: how long the gift lasts, such as "1 month", 2: price. */
			return sprintf( __( '%1$s for %2$s', 'newspack-plugin' ), esc_html( Gift_Subscriptions::get_product_length_label( $product ) ), $price );
		}
		return \WC_Subscriptions_Product::get_price_string( $product );
	}

	/**
	 * The gifts a reader gave.
	 *
	 * @param \WC_Subscription[] $given Gifts.
	 */
	public static function render_given_section( array $given ): void {
		if ( empty( $given ) ) {
			return;
		}
		?>
		<section class="newspack-my-account__subscriptions newspack-my-account__subscriptions--gifts">
			<h2><?php esc_html_e( 'Gifts you’ve given', 'newspack-plugin' ); ?></h2>
			<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3 newspack-my-account__subscription-list">
				<?php
				foreach ( $given as $subscription ) {
					self::render_given_card( $subscription );
				}
				?>
			</div>
		</section>
		<?php
	}

	/**
	 * A gift waiting for a reader who already has access: they choose when it starts.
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
		$end = \wcs_add_time( max( 1, (int) $subscription->get_billing_interval() ), (string) $subscription->get_billing_period(), time() );
		ob_start();
		?>
		<p>
			<?php
			/* translators: %s: date the gift would end. */
			echo esc_html( sprintf( __( 'Your gift and your subscription will run at the same time. Your subscription renews as usual, and your gift ends on %s.', 'newspack-plugin' ), My_Account_Donations::format_timestamp( $end ) ) );
			?>
		</p>
		<p><?php esc_html_e( 'To use the gift instead of paying, cancel your subscription first, then start the gift.', 'newspack-plugin' ); ?></p>
		<input type="hidden" name="<?php echo esc_attr( Gift_Subscriptions::FORM_ACTION_FIELD ); ?>" value="start">
		<input type="hidden" name="subscription_id" value="<?php echo esc_attr( $subscription->get_id() ); ?>">
		<?php
		wp_nonce_field( Gift_Subscriptions::FORM_ACTION_FIELD . '_start_' . $subscription->get_id() );
		Newspack_UI::generate_modal(
			[
				'id'          => $modal_id,
				'title'       => __( 'Start your gift now?', 'newspack-plugin' ),
				'content'     => ob_get_clean(),
				'form'        => 'post',
				'form_action' => \wc_get_account_endpoint_url( 'subscriptions' ),
				'actions'     => [
					'confirm' => [
						'label' => __( 'Start gift', 'newspack-plugin' ),
						'type'  => 'primary',
					],
					'cancel'  => [
						'label'  => __( 'Not now', 'newspack-plugin' ),
						'type'   => 'ghost',
						'action' => 'close',
					],
				],
			]
		);
	}

	/**
	 * The dialog the gift link opens for a signed-out reader. Opening the gift
	 * takes a click, so a mail scanner that follows the link opens nothing.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param string           $key          Key from the gift email.
	 */
	public static function render_open_dialog( \WC_Subscription $subscription, string $key ): void {
		ob_start();
		?>
		<p>
			<?php
			/* translators: 1: name of the reader who gave the gift, 2: what the gift is, such as "1 month of Digital access". */
			echo esc_html( sprintf( __( '%1$s sent you %2$s.', 'newspack-plugin' ), Gift_Subscriptions::get_giver_name( $subscription ), Gift_Subscriptions::get_description( $subscription ) ) );
			?>
		</p>
		<input type="hidden" name="action" value="<?php echo esc_attr( Gift_Subscriptions::OPEN_ACTION ); ?>">
		<input type="hidden" name="<?php echo esc_attr( Gift_Subscriptions::LINK_GIFT_ARG ); ?>" value="<?php echo esc_attr( $subscription->get_id() ); ?>">
		<input type="hidden" name="<?php echo esc_attr( Gift_Subscriptions::LINK_KEY_ARG ); ?>" value="<?php echo esc_attr( $key ); ?>">
		<?php
		echo '<div class="newspack-ui">';
		Newspack_UI::generate_modal(
			[
				'id'          => 'open-gift',
				'state'       => 'open',
				'title'       => __( 'Open your gift', 'newspack-plugin' ),
				'content'     => ob_get_clean(),
				'form'        => 'post',
				'form_action' => \admin_url( 'admin-post.php' ),
				'actions'     => [
					'confirm' => [
						'label' => __( 'Open gift', 'newspack-plugin' ),
						'type'  => 'primary',
					],
					'cancel'  => [
						'label'  => __( 'Not now', 'newspack-plugin' ),
						'type'   => 'ghost',
						'action' => 'close',
					],
				],
			]
		);
		echo '</div>';
	}

	/**
	 * When a gift is the reader's only access, tell them before it ends, and
	 * after, so they can subscribe.
	 *
	 * @param \WC_Subscription[] $current  Current subscriptions.
	 * @param \WC_Subscription[] $previous Previous subscriptions.
	 * @param int                $user_id  Reader.
	 */
	public static function render_renewal_prompt( array $current, array $previous, int $user_id ): void {
		$plans = Subscriptions_Tiers::get_tiers_by_frequency();
		$plans = array_filter(
			array_map(
				function ( $products ) {
					return array_values(
						array_filter(
							$products,
							function ( $product ) {
								return ! Donations::is_donation_product( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() );
							}
						)
					);
				},
				$plans
			)
		);
		if ( empty( $plans ) || ! class_exists( '\Newspack_Blocks\Modal_Checkout' ) ) {
			return;
		}
		$own = array_filter(
			$current,
			function ( $subscription ) use ( $user_id ) {
				return ! Gift_Subscriptions::is_recipient( $subscription, $user_id ) && ! My_Account_Donations::is_donation_subscription( $subscription );
			}
		);
		if ( $own ) {
			return;
		}
		$gifts = array_filter(
			$current,
			function ( $subscription ) use ( $user_id ) {
				return Gift_Subscriptions::is_recipient( $subscription, $user_id );
			}
		);
		$title = '';
		$text  = '';
		if ( $gifts ) {
			$gift   = end( $gifts );
			$end    = (int) $gift->get_time( 'end' );
			$window = ( 'year' === $gift->get_billing_period() ? self::ENDING_SOON_YEARS : self::ENDING_SOON_DAYS ) * DAY_IN_SECONDS;
			if ( ! $end || $end - time() > $window ) {
				return;
			}
			/* translators: 1: name of the reader who gave the gift, 2: date it ends. */
			$text = sprintf( __( 'Your gift from %1$s ends on %2$s. Subscribe to keep reading without a break.', 'newspack-plugin' ), Gift_Subscriptions::get_giver_name( $gift ), My_Account_Donations::format_timestamp( $end ) );
		} else {
			$ended = null;
			foreach ( $previous as $subscription ) {
				if ( Gift_Subscriptions::is_recipient( $subscription, $user_id ) ) {
					$ended = $subscription;
					break;
				}
			}
			if ( ! $ended || $previous[0] !== $ended ) {
				return;
			}
			/* translators: %s: site title. */
			$title = sprintf( __( 'Keep reading %s', 'newspack-plugin' ), get_bloginfo( 'name' ) );
			/* translators: 1: name of the reader who gave the gift, 2: date it ended. */
			$text = sprintf( __( 'Your gift from %1$s ended on %2$s.', 'newspack-plugin' ), Gift_Subscriptions::get_giver_name( $ended ), My_Account_Donations::format_timestamp( My_Account_Subscriptions::get_end_timestamp( $ended ) ) );
		}
		\Newspack_Blocks\Modal_Checkout::enqueue_modal();
		$label = __( 'See subscription options', 'newspack-plugin' );
		self::render_callout( $title, $text, self::get_button( $label, 'primary', [ 'data-newspack-gift-modal' => self::PLANS_PICKER_ID ] ) );
		self::render_plan_picker( self::PLANS_PICKER_ID, $label, '', $plans, false );
	}
}
