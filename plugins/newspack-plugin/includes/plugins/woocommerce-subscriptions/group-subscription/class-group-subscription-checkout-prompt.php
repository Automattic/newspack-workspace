<?php
/**
 * Newspack Group Subscriptions - post-checkout prompt.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Points the buyer of a group subscription at the group's page from the order
 * confirmation, so filling the seats they just paid for is the next step rather
 * than something to find in My Account later.
 */
class Group_Subscription_Checkout_Prompt {
	/**
	 * Click handler for the modal's link.
	 *
	 * The modal renders in an iframe, and leaving it by plain navigation skips the
	 * modal's close flow: the post-checkout newsletter signup never opens, and the
	 * pending checkout Reader Activation keeps would reopen this cart on a later
	 * login. So the link hands the group page to the modal as its after-success
	 * destination and closes it, the same way a configured redirect does. Without
	 * the modal script, `target="_top"` still takes the reader there.
	 */
	const MODAL_LINK_ONCLICK = "if(!parent.newspackCloseModalCheckout){return true;}[['after_success_url',this.href],['after_success_behavior','custom']].forEach(function(f){var i=document.querySelector('input[name=\"'+f[0]+'\"]');if(!i){i=document.createElement('input');i.type='hidden';i.name=f[0];document.body.appendChild(i);}i.setAttribute('value',f[1]);});parent.newspackCloseModalCheckout();return false;";

	/**
	 * Managed group subscriptions per order and user, so the prompt and the steps of one
	 * confirmation share a single lookup.
	 *
	 * @var array<string, \WC_Subscription[]>
	 */
	private static array $managed_cache = [];

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		// The group page this prompt links to exists only behind the Access Control feature flag.
		if ( ! Content_Gate::is_newspack_feature_enabled() ) {
			return;
		}
		\add_action( 'woocommerce_before_thankyou', [ __CLASS__, 'render_for_order_id' ], 10, 1 );
		// The modal checkout replaces WooCommerce's thank-you template, so the hook above
		// never fires inside the modal. Its template fires this one only for a valid order key.
		// The hook's name really is spelled "newpack"; correcting it here disconnects the modal.
		\add_action( 'newpack_blocks_modal_checkout_thankyou', [ __CLASS__, 'render_for_modal_checkout' ], 10, 0 );
		// Fires inside the modal's confirmation, just before its Continue button.
		\add_action( 'newspack_blocks_modal_checkout_thankyou_steps', [ __CLASS__, 'render_steps_for_modal_checkout' ], 10, 1 );
	}

	/**
	 * Render the optional setup steps on the modal checkout's confirmation screen.
	 *
	 * @param \WC_Order|false $order The order the template validated.
	 */
	public static function render_steps_for_modal_checkout( $order = false ): void {
		if ( $order instanceof \WC_Order ) {
			echo self::get_steps_html( $order, \get_current_user_id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Render the prompt on WooCommerce's order-received page.
	 *
	 * @param int|string $order_id The order ID.
	 */
	public static function render_for_order_id( int|string $order_id ): void {
		$order = \wc_get_order( $order_id );
		if ( $order ) {
			echo self::get_prompt_html( $order, \get_current_user_id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Render the prompt on the modal checkout's confirmation screen.
	 */
	public static function render_for_modal_checkout(): void {
		$order_id = absint( \get_query_var( 'order-received' ) );
		$order    = $order_id ? \wc_get_order( $order_id ) : false;
		if ( $order ) {
			echo self::get_prompt_html( $order, \get_current_user_id(), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Get the group subscriptions an order created that a user can manage.
	 *
	 * A manager check, not an owner check: it keeps the prompt off a confirmation
	 * page viewed by anyone the group page would turn away. A group still waiting on
	 * payment, such as one bought by check, is left out too: it can't take invites
	 * until it is active.
	 *
	 * @param \WC_Order|false $order   The order.
	 * @param int             $user_id The viewing user's ID.
	 *
	 * @return \WC_Subscription[] The subscriptions.
	 */
	public static function get_managed_group_subscriptions( $order, int $user_id ): array {
		if ( ! $user_id || ! $order instanceof \WC_Order || ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return [];
		}
		$cache_key = $order->get_id() . ':' . $user_id;
		if ( ! isset( self::$managed_cache[ $cache_key ] ) ) {
			self::$managed_cache[ $cache_key ] = self::find_managed_group_subscriptions( $order, $user_id );
		}
		return self::$managed_cache[ $cache_key ];
	}

	/**
	 * Forget the memoised lookups, for tests that rebuild orders under reused IDs.
	 */
	public static function reset_cache(): void {
		self::$managed_cache = [];
	}

	/**
	 * Look up the group subscriptions an order created that a user can manage.
	 *
	 * @param \WC_Order $order   The order.
	 * @param int       $user_id The viewing user's ID.
	 *
	 * @return \WC_Subscription[] The subscriptions.
	 */
	private static function find_managed_group_subscriptions( \WC_Order $order, int $user_id ): array {
		// The prompt shows only where the group page it links to would render. A reader
		// whose payment didn't verify their email (an offline gateway, say) would find a
		// verification prompt there instead of the invite form.
		if ( ! Group_Subscription_MyAccount::is_group_page_available() || WooCommerce_My_Account::is_account_locked_for_user( $user_id ) ) {
			return [];
		}
		return array_values(
			array_filter(
				\wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'parent' ] ),
				fn ( $subscription ): bool => Group_Subscription::is_group_subscription( $subscription )
					&& Group_Subscription_MyAccount::is_subscription_active( $subscription )
					&& Group_Subscription::user_is_manager( $user_id, $subscription )
			)
		);
	}

	/**
	 * Get the prompt markup for an order, or an empty string when there is nothing to prompt.
	 *
	 * @param \WC_Order|false $order    The order.
	 * @param int             $user_id  The viewing user's ID.
	 * @param bool            $is_modal Whether the markup renders inside the modal checkout.
	 *
	 * @return string The markup.
	 */
	public static function get_prompt_html( $order, int $user_id, bool $is_modal = false ): string {
		$subscriptions = self::get_managed_group_subscriptions( $order, $user_id );
		if ( empty( $subscriptions ) ) {
			return '';
		}
		if ( $is_modal ) {
			// The steps stand in for the link when they have something to offer.
			return 1 === count( $subscriptions ) && ! empty( self::get_steps( $subscriptions[0] ) ) ? '' : self::get_modal_link_html( $subscriptions );
		}
		$label        = Group_Subscription::get_label_lower( 'singular' );
		$box_class    = 'woocommerce-info';
		$button_class = 'button';

		ob_start();
		foreach ( $subscriptions as $subscription ) {
			$settings     = Group_Subscription_Settings::get_subscription_settings( $subscription );
			$capacity     = Group_Subscription::get_member_capacity( $subscription );
			$available    = null === $capacity ? null : max( 0, $capacity - Group_Subscription_Seats::get_occupancy( $subscription ) );
			/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
			$button_label = sprintf( __( 'Add %s members', 'newspack-plugin' ), $label );
			if ( null === $available ) {
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				$seats_text = sprintf( __( 'Your %s has no seat limit.', 'newspack-plugin' ), $label );
			} elseif ( 0 === $available ) {
				// Invites would be refused, so point at the page rather than at adding people.
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				$seats_text = sprintf( __( 'Every seat in your %s is taken.', 'newspack-plugin' ), $label );
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				$button_label = sprintf( __( 'Manage your %s', 'newspack-plugin' ), $label );
			} else {
				$seats_text = sprintf(
					/* translators: 1: number of seats available, 2: lowercase singular group label (e.g. "group", "team"). */
					_n( '%1$s seat is available in your %2$s.', '%1$s seats are available in your %2$s.', $available, 'newspack-plugin' ),
					number_format_i18n( $available ),
					$label
				);
			}
			// An order can create more than one group, so each link names its group for screen readers.
			$name_id = 'newspack-group-subscription-checkout-prompt-' . $subscription->get_id();
			?>
			<div class="newspack-group-subscription-checkout-prompt <?php echo esc_attr( $box_class ); ?>">
				<p>
					<strong id="<?php echo esc_attr( $name_id ); ?>"><?php echo esc_html( $settings['name'] ); ?></strong><br>
					<?php echo esc_html( $seats_text ); ?>
				</p>
				<a
					class="<?php echo esc_attr( $button_class ); ?>"
					href="<?php echo esc_url( Group_Subscription_MyAccount::get_group_url( $subscription ) ); ?>"
					aria-describedby="<?php echo esc_attr( $name_id ); ?>"
				>
					<?php echo esc_html( $button_label ); ?>
				</a>
			</div>
			<?php
		}
		return (string) ob_get_clean();
	}

	/**
	 * The modal confirmation's link under its Continue button: a single group links to its
	 * own page, an order that created several to the list of groups.
	 *
	 * @param \WC_Subscription[] $subscriptions The group subscriptions the order created.
	 *
	 * @return string The markup.
	 */
	private static function get_modal_link_html( array $subscriptions ): string {
		if ( 1 === count( $subscriptions ) ) {
			$url = Group_Subscription_MyAccount::get_group_url( $subscriptions[0] );
			$label = Group_Subscription::get_label_lower( 'singular' );
			if ( 0 === Group_Subscription_Bulk_Invite::seats_available( $subscriptions[0] ) ) {
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				$link_text = sprintf( __( 'Manage your %s', 'newspack-plugin' ), $label );
			} else {
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				$link_text = sprintf( __( 'Add %s members', 'newspack-plugin' ), $label );
			}
		} else {
			$url = \wc_get_endpoint_url( Group_Subscription_MyAccount::GROUP_ENDPOINT, '', \wc_get_page_permalink( 'myaccount' ) );
			/* translators: %s: lowercase plural group label (e.g. "groups", "teams"). */
			$link_text = sprintf( __( 'Manage your %s', 'newspack-plugin' ), Group_Subscription::get_label_lower( 'plural' ) );
		}
		return sprintf(
			'<div class="newspack-group-subscription-checkout-prompt newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--align-center newspack-ui__spacing-top--3"><a class="newspack-ui__link" href="%1$s" target="_top" onclick="%2$s">%3$s</a></div>',
			\esc_url( $url ),
			\esc_attr( self::MODAL_LINK_ONCLICK ),
			\esc_html( $link_text )
		);
	}

	/**
	 * The optional steps to offer the buyer of a new group: naming it, unless it already
	 * has a name (a site can name groups after the buyer's billing details), and inviting
	 * people, unless every seat is taken.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 *
	 * @return string[] Step keys, in order.
	 */
	public static function get_steps( \WC_Subscription $subscription ): array {
		$steps = [];
		if ( ! Group_Subscription_Settings::has_name( $subscription ) ) {
			$steps[] = 'name';
		}
		if ( 0 !== Group_Subscription_Bulk_Invite::seats_available( $subscription ) ) {
			$steps[] = 'invite';
		}
		return $steps;
	}

	/**
	 * Markup of the setup steps for an order's single new group, or an empty string when
	 * the buyer doesn't manage exactly one group or has no step to take. The panel is
	 * hidden until the script reveals it when the buyer presses the Continue button that follows.
	 *
	 * @param \WC_Order|false $order   The order.
	 * @param int             $user_id The viewing user's ID.
	 *
	 * @return string The markup.
	 */
	public static function get_steps_html( $order, int $user_id ): string {
		$subscriptions = self::get_managed_group_subscriptions( $order, $user_id );
		if ( 1 !== count( $subscriptions ) ) {
			return '';
		}
		$subscription = $subscriptions[0];
		$steps        = self::get_steps( $subscription );
		if ( empty( $steps ) ) {
			return '';
		}
		$label       = Group_Subscription::get_label_lower( 'singular' );
		$label_title = Group_Subscription::get_label( 'singular' );
		$total       = count( $steps );
		$seats       = Group_Subscription_Bulk_Invite::seats_available( $subscription );
		$help_list = __( 'Enter one address, or several separated by commas, spaces or new lines.', 'newspack-plugin' );
		if ( null !== $seats && $seats <= Group_Subscription_Bulk_Invite::MAX_INVITES ) {
			/* translators: %s: number of people who can still be invited. Plural forms apply. */
			$help_limit = sprintf( _n( 'You can invite %s more person.', 'You can invite %s more people.', $seats, 'newspack-plugin' ), number_format_i18n( $seats ) );
		} else {
			/* translators: %s: the most people one list may invite. Plural forms apply. */
			$help_limit = sprintf( _n( 'Up to %s person at a time.', 'Up to %s people at a time.', Group_Subscription_Bulk_Invite::MAX_INVITES, 'newspack-plugin' ), number_format_i18n( Group_Subscription_Bulk_Invite::MAX_INVITES ) );
		}
		$progress = static function ( int $position, string $id ) use ( $total ): string {
			if ( $total < 2 ) {
				return '';
			}
			/* translators: 1: current step number, 2: total number of steps. */
			return '<p id="' . \esc_attr( $id ) . '" class="newspack-ui__helper-text newspack-group-setup__progress">' . \esc_html( sprintf( __( 'Step %1$d of %2$d', 'newspack-plugin' ), $position, $total ) ) . '</p>';
		};

		ob_start();
		?>
		<div
			class="newspack-group-setup newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-5"
			hidden
			data-subscription-id="<?php echo esc_attr( $subscription->get_id() ); ?>"
			data-rest-url="<?php echo esc_url( \rest_url( Group_Subscription_API::NAMESPACE ) ); ?>"
			data-nonce="<?php echo esc_attr( \wp_create_nonce( 'wp_rest' ) ); ?>"
			data-error-text="<?php echo esc_attr( __( 'Something went wrong. Try again.', 'newspack-plugin' ) ); ?>"
			data-unfinished-text="<?php echo esc_attr( __( 'The request didn\'t finish, so some invitations may have been sent. Check the group page before trying again.', 'newspack-plugin' ) ); ?>"
			data-copied-text="<?php echo esc_attr( __( 'Invite link copied.', 'newspack-plugin' ) ); ?>"
			data-copy-failed-text="<?php echo esc_attr( __( 'Couldn\'t get the link. Try again.', 'newspack-plugin' ) ); ?>"
			data-copy-blocked-text="<?php echo esc_attr( __( 'Your browser blocked copying. Select the link below and copy it.', 'newspack-plugin' ) ); ?>"
			data-invalid-email-text="<?php echo esc_attr( __( 'Enter a valid email address.', 'newspack-plugin' ) ); ?>"
		>
			<?php if ( in_array( 'name', $steps, true ) ) : ?>
				<section class="newspack-group-setup__step newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3" data-step="name" aria-labelledby="newspack-group-setup-name-title<?php echo $total > 1 ? ' newspack-group-setup-name-progress' : ''; ?>">
					<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-half">
						<?php echo $progress( 1, 'newspack-group-setup-name-progress' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<h3 id="newspack-group-setup-name-title" class="newspack-ui__font--m" tabindex="-1">
							<?php
							/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
							echo esc_html( sprintf( __( 'Name your %s', 'newspack-plugin' ), $label ) );
							?>
						</h3>
					</div>
					<form class="newspack-group-setup__form newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3" novalidate>
						<p>
							<label for="newspack-group-setup-name">
								<?php
								/* translators: %s: singular group label (e.g. "Group", "Team"). */
								echo esc_html( sprintf( __( '%s name', 'newspack-plugin' ), $label_title ) );
								?>
							</label>
							<input type="text" id="newspack-group-setup-name" name="name" maxlength="<?php echo esc_attr( Group_Subscription_Settings::GROUP_NAME_MAX_LENGTH ); ?>" autocomplete="off" aria-describedby="newspack-group-setup-name-help newspack-group-setup-name-error">
							<span id="newspack-group-setup-name-help" class="newspack-ui__helper-text"><?php esc_html_e( 'Members see this name in their account. You can change it later.', 'newspack-plugin' ); ?></span>
							<span id="newspack-group-setup-name-error" class="newspack-ui__inline-error newspack-group-setup__error hidden" role="alert">
								<?php Newspack_UI::print_notice_icon( 'error' ); ?>
								<span class="newspack-group-setup__error-text"></span>
							</span>
						</p>
						<div class="newspack-group-setup__actions newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--align-center newspack-ui__stack--gap-3">
							<button type="submit" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide"><span><?php esc_html_e( 'Save name', 'newspack-plugin' ); ?></span></button>
							<button type="button" class="newspack-ui__link" data-skip><?php esc_html_e( 'Skip', 'newspack-plugin' ); ?></button>
						</div>
					</form>
				</section>
			<?php endif; ?>
			<?php if ( in_array( 'invite', $steps, true ) ) : ?>
				<section class="newspack-group-setup__step newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3" data-step="invite" aria-labelledby="newspack-group-setup-invite-title<?php echo $total > 1 ? ' newspack-group-setup-invite-progress' : ''; ?>"<?php echo in_array( 'name', $steps, true ) ? ' hidden' : ''; ?>>
					<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-half">
						<?php echo $progress( $total, 'newspack-group-setup-invite-progress' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<h3 id="newspack-group-setup-invite-title" class="newspack-ui__font--m" tabindex="-1"><?php esc_html_e( 'Invite people', 'newspack-plugin' ); ?></h3>
						<p class="newspack-ui__color-text-gray">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: duration label like "30 days" or "1 hour". */
									__( 'Each person gets an email with a link to join. The link expires in %s.', 'newspack-plugin' ),
									Group_Subscription_Invite::get_expiration_label()
								)
							);
							?>
						</p>
					</div>
					<form class="newspack-group-setup__form newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3" novalidate>
						<p>
							<label for="newspack-group-setup-emails"><?php esc_html_e( 'Email addresses', 'newspack-plugin' ); ?></label>
							<textarea id="newspack-group-setup-emails" name="emails" rows="3" autocomplete="off" aria-describedby="newspack-group-setup-emails-help newspack-group-setup-emails-error"></textarea>
							<span id="newspack-group-setup-emails-help" class="newspack-ui__helper-text"><span><?php echo esc_html( $help_list ); ?></span> <span><?php echo esc_html( $help_limit ); ?></span></span>
							<span id="newspack-group-setup-emails-error" class="newspack-ui__inline-error newspack-group-setup__error hidden" role="alert">
								<?php Newspack_UI::print_notice_icon( 'error' ); ?>
								<span class="newspack-group-setup__error-text"></span>
							</span>
						</p>
						<div class="newspack-group-setup__actions newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--align-center newspack-ui__stack--gap-3">
							<button
								type="submit"
								class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide"
								data-single-label="<?php echo esc_attr( __( 'Send invitation', 'newspack-plugin' ) ); ?>"
								data-several-label="<?php echo esc_attr( __( 'Send invitations', 'newspack-plugin' ) ); ?>"
							><span><?php esc_html_e( 'Send invitation', 'newspack-plugin' ); ?></span></button>
							<button type="button" class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--wide newspack-group-setup__copy-link"><?php esc_html_e( 'Copy invite link', 'newspack-plugin' ); ?></button>
							<span class="newspack-ui__inline-error newspack-group-setup__copy-error hidden" role="alert">
								<?php Newspack_UI::print_notice_icon( 'error' ); ?>
								<span class="newspack-group-setup__error-text"></span>
							</span>
							<input type="text" class="newspack-group-setup__copy-fallback hidden" readonly aria-label="<?php esc_attr_e( 'Invite link', 'newspack-plugin' ); ?>">
							<button type="button" class="newspack-ui__link" data-skip><?php esc_html_e( 'Skip', 'newspack-plugin' ); ?></button>
						</div>
					</form>
				</section>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
Group_Subscription_Checkout_Prompt::init();
