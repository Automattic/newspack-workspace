<?php
/**
 * Custom template to manage group subscription members.
 * IMPORTANT: This template is supported only in My Account UI v1 and is not a standard WooCommerce Subscriptions template.
 *
 * @author   Newspack
 * @category WooCommerce Subscriptions/Templates
 * @package  Newspack
 */

namespace Newspack;

use Newspack\Newspack_UI_Icons;

defined( 'ABSPATH' ) || exit;

\do_action( 'newspack_woocommerce_before_subscription_header', $subscription, $actions );
// Both lists pass through public filters, so normalize to ints: the strict in_array()
// and integer-keyed lookup below shouldn't depend on what a filter returns.
$members              = array_map( 'intval', Group_Subscription::get_members( $subscription ) );
$managers             = array_map( 'intval', Group_Subscription::get_managers( $subscription ) );
// array_unique() guards against a user appearing in both lists (e.g. the owner also carrying
// member meta), which would otherwise render two rows for the same person.
$managers_and_members = array_values( array_unique( array_merge( $managers, $members ) ) );
// Batch-load every row's user once, instead of one get_user_by() per row. The non-empty
// guard matters: get_users() with an empty 'include' would return every site user.
$members_by_id = [];
if ( ! empty( $managers_and_members ) ) {
	foreach ( get_users( [ 'include' => $managers_and_members ] ) as $member_user ) {
		$members_by_id[ $member_user->ID ] = $member_user;
	}
}
$all_invites          = Group_Subscription_Invite::get_invites( $subscription );
$pending_invites      = Group_Subscription_Invite::get_invites( $subscription, false );
$current_user_id      = get_current_user_id();
$invite_link          = Group_Subscription_Invite::get_link_invite( $subscription );
$invite_link_url      = $invite_link ? Group_Subscription_Invite::get_link_invite_url( $subscription->get_id(), $invite_link['key'] ) : '';
$seats               = Group_Subscription_MyAccount::get_seats( $subscription );
$is_at_limit         = Group_Subscription_MyAccount::is_full( $seats );
$is_manageable       = Group_Subscription_MyAccount::is_subscription_manageable( $subscription );
// Role changes (and touching peer managers) are the owner's call; a manager only manages plain members.
$viewer_is_owner     = $current_user_id === (int) $subscription->get_user_id();
$is_active           = Group_Subscription_MyAccount::is_subscription_active( $subscription );
$active_tab          = ( isset( $_GET['activeTab'] ) && 'invites' === sanitize_key( wp_unslash( $_GET['activeTab'] ) ) ) ? 'invites' : 'members'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$group_label_lower   = Group_Subscription::get_label_lower( 'singular' );
$is_completely_empty = empty( $members ) && empty( $all_invites );
$owner_id            = (int) $subscription->get_user_id();
$is_owner_seatless   = Group_Subscription::is_seatless_owner( $owner_id, $subscription );

/**
 * Render a search field that narrows a table's rows client-side when it's submitted (see
 * src/my-account/v1/group-member-search.ts). The page renders every row, so a group
 * of a few hundred filters without a request.
 *
 * @param string $list            'members' or 'invites'; keys the element IDs.
 * @param int    $row_count       Rows in the table; the field is left out when there are too few to search.
 * @param string $label           Accessible label; says what the field matches on.
 * @param string $button_label    Accessible name of the search button.
 * @param string $status_template Result count announced to screen readers, with %1$d
 *                                (matching rows) and %2$d (all rows) placeholders.
 */
$render_search_field = static function ( string $list, int $row_count, string $label, string $button_label, string $status_template ): void {
	if ( ! Group_Subscription_MyAccount::has_search( $row_count ) ) {
		return;
	}
	$input_id = 'newspack-my-account__group_subscription__search-' . $list;
	?>
	<form class="newspack-my-account__group_subscription__search" role="search" data-status-template="<?php echo esc_attr( $status_template ); ?>">
		<label for="<?php echo esc_attr( $input_id ); ?>" class="screen-reader-text"><?php echo esc_html( $label ); ?></label>
		<div class="newspack-my-account__group_subscription__search-field">
			<input
				type="search"
				id="<?php echo esc_attr( $input_id ); ?>"
				aria-controls="newspack-my-account__group_subscription__table-<?php echo esc_attr( $list ); ?>"
				placeholder="<?php echo esc_attr( $label ); ?>"
				autocomplete="off"
			>
			<button type="submit" class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--icon newspack-my-account__group_subscription__search-button" disabled>
				<?php Newspack_UI_Icons::print_svg( 'search' ); ?>
				<span class="screen-reader-text"><?php echo esc_html( $button_label ); ?></span>
			</button>
		</div>
		<p class="screen-reader-text newspack-my-account__group_subscription__search-status" data-search-status aria-live="polite"></p>
	</form>
	<?php
};
?>
<?php if ( ! $is_manageable ) : ?>
	<div class="newspack-ui__notice newspack-ui__notice--info newspack-my-account__group_subscription__inactive-notice" role="status">
		<?php Newspack_UI::print_notice_icon( 'info' ); ?>
		<p class="newspack-ui__spacing-top--0 newspack-ui__spacing-bottom--0">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: lowercase singular group label. */
					__( 'This %s is no longer active, so members can\'t be invited, removed, or updated.', 'newspack-plugin' ),
					$group_label_lower
				)
			);
			?>
		</p>
	</div>
<?php endif; ?>

<div class="newspack-my-account__group_subscription__content" data-subscription-id="<?php echo esc_attr( $subscription->get_id() ); ?>" data-invite-link="<?php echo esc_attr( $invite_link_url ); ?>">
<?php
if ( $is_active && null !== $seats['capacity'] && ! $is_completely_empty ) :
	$seats_hint = Group_Subscription_MyAccount::get_seats_hint( $seats, Group_Subscription_MyAccount::can_change_seats( $subscription, $current_user_id ) );
	?>
	<section class="newspack-my-account__group-seats">
		<div class="newspack-ui__box newspack-ui__spacing-bottom--0 newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1">
			<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--wrap newspack-ui__stack--justify-between newspack-ui__stack--align-baseline newspack-ui__stack--gap-1">
				<p class="newspack-ui__font--bold"><?php echo esc_html( Group_Subscription_MyAccount::get_seats_label( $seats ) ); ?></p>
				<?php if ( $seats['free'] > 0 ) : ?>
					<p class="newspack-ui__font--xs newspack-ui__color-text-gray">
						<?php
						/* translators: %s: number of seats still free */
						echo esc_html( sprintf( _n( '%s left', '%s left', $seats['free'], 'newspack-plugin' ), number_format_i18n( $seats['free'] ) ) );
						?>
					</p>
				<?php endif; ?>
			</div>
			<div class="newspack-ui__meter" aria-hidden="true">
				<span class="newspack-ui__meter__fill" style="width: <?php echo esc_attr( Group_Subscription_MyAccount::get_seats_fill( $seats ) ); ?>%"></span>
			</div>
			<?php if ( '' !== $seats_hint ) : ?>
				<p id="newspack-my-account__group-seats__hint" class="newspack-ui__font--xs newspack-ui__color-text-gray"><?php echo esc_html( $seats_hint ); ?></p>
			<?php endif; ?>
		</div>
	</section>
<?php endif; ?>
<?php
if ( $viewer_is_owner && $is_manageable ) :
	$is_seat_unavailable = $is_owner_seatless && $is_at_limit;
	if ( $is_owner_seatless ) {
		$owner_seat_text = sprintf(
			/* translators: %s: lowercase singular group label. */
			__( 'You manage this %s without a seat, so it doesn\'t give you access to what it includes.', 'newspack-plugin' ),
			$group_label_lower
		);
		if ( $is_seat_unavailable ) {
			$owner_seat_text .= ' ' . Group_Subscription_MyAccount::get_owner_seat_full_message( $subscription );
		} elseif ( $is_active ) {
			$owner_seat_text .= ' ' . __( 'Take a seat to get access.', 'newspack-plugin' );
		}
	} elseif ( null === $seats['capacity'] ) {
		$owner_seat_text = sprintf(
			/* translators: %s: lowercase singular group label. */
			__( 'You have a seat in this %s. If you only manage it, you can give up your seat and the access that comes with it.', 'newspack-plugin' ),
			$group_label_lower
		);
	} else {
		$owner_seat_text = sprintf(
			/* translators: %s: lowercase singular group label. */
			__( 'You have a seat in this %s. If you only manage it, you can give up your seat for someone else to use.', 'newspack-plugin' ),
			$group_label_lower
		);
	}
	?>
	<section class="newspack-my-account__group-owner-seat" aria-labelledby="newspack-my-account__group-owner-seat__title">
		<div class="newspack-ui__box newspack-ui__spacing-bottom--0 newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1">
			<h2 id="newspack-my-account__group-owner-seat__title" class="newspack-ui__font--s"><?php esc_html_e( 'Your seat', 'newspack-plugin' ); ?></h2>
			<p id="newspack-my-account__group-owner-seat__description" class="newspack-ui__font--xs newspack-ui__color-text-gray"><?php echo esc_html( $owner_seat_text ); ?></p>
			<?php if ( ! $is_owner_seatless ) : ?>
				<div>
					<button type="button" class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--small newspack-my-account__group_subscription__give-up-seat" aria-describedby="newspack-my-account__group-owner-seat__description">
						<?php esc_html_e( 'Give up my seat', 'newspack-plugin' ); ?>
					</button>
				</div>
			<?php elseif ( ! $is_seat_unavailable ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( Group_Subscription_MyAccount::SET_OWNER_SEAT_NONCE_ACTION ); ?>">
					<input type="hidden" name="subscription_id" value="<?php echo esc_attr( $subscription->get_id() ); ?>">
					<input type="hidden" name="seat" value="take">
					<?php wp_nonce_field( Group_Subscription_MyAccount::SET_OWNER_SEAT_NONCE_ACTION ); ?>
					<button type="submit" class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--small" aria-describedby="newspack-my-account__group-owner-seat__description">
						<?php esc_html_e( 'Take a seat', 'newspack-plugin' ); ?>
					</button>
				</form>
			<?php endif; ?>
		</div>
	</section>
<?php endif; ?>
<?php
if ( $is_completely_empty ) :
	$empty_copy = Group_Subscription_MyAccount::get_empty_group_copy( $seats, $is_active );
	?>
	<div class="newspack-ui__box newspack-ui__box--border newspack-ui__box--text-center newspack-ui__box--2x-large newspack-my-account__group_subscription__empty">
		<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--align-center newspack-ui__stack--gap-1">
			<h2 class="newspack-ui__font--m"><?php echo esc_html( $empty_copy['heading'] ); ?></h2>
			<?php if ( '' !== $empty_copy['text'] ) : ?>
				<p class="newspack-ui__spacing-top--0 newspack-ui__spacing-bottom--3"><?php echo esc_html( $empty_copy['text'] ); ?></p>
			<?php endif; ?>
			<?php if ( $is_active ) : ?>
				<div class="newspack-my-account__group_subscription__empty-actions">
					<button type="button" class="newspack-ui__button newspack-ui__button--primary newspack-my-account__subscription--invite"<?php echo $is_at_limit ? ' aria-disabled="true" aria-describedby="newspack-my-account__group-seats__hint"' : ''; ?>><?php esc_html_e( 'Invite by email', 'newspack-plugin' ); ?></button>
					<button type="button" class="newspack-ui__button newspack-ui__button--secondary newspack-my-account__group_subscription__invite-link__copy" data-error-text="<?php echo esc_attr( __( 'Couldn\'t copy. Try again.', 'newspack-plugin' ) ); ?>"><span><?php esc_html_e( 'Copy invite link', 'newspack-plugin' ); ?></span></button>
				</div>
			<?php endif; ?>
		</div>
	</div>
<?php else : ?>
	<div class="newspack-ui__tabs newspack-my-account__group_subscription__tabs">
		<div class="newspack-ui__tabs__list" role="tablist">
			<button
				type="button"
				role="tab"
				id="newspack-my-account__group_subscription__tab-members"
				aria-controls="newspack-my-account__group_subscription__panel-members"
				aria-selected="<?php echo 'members' === $active_tab ? 'true' : 'false'; ?>"
				tabindex="<?php echo 'members' === $active_tab ? '0' : '-1'; ?>"
				class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--small<?php echo 'members' === $active_tab ? ' selected' : ''; ?>"
			>
				<?php esc_html_e( 'Members', 'newspack-plugin' ); ?>
				<span class="newspack-ui__badge newspack-ui__badge--secondary newspack-group-subscription--members-count"><?php echo esc_html( count( $managers_and_members ) ); ?></span>
			</button>
			<button
				type="button"
				role="tab"
				id="newspack-my-account__group_subscription__tab-invites"
				aria-controls="newspack-my-account__group_subscription__panel-invites"
				aria-selected="<?php echo 'invites' === $active_tab ? 'true' : 'false'; ?>"
				tabindex="<?php echo 'invites' === $active_tab ? '0' : '-1'; ?>"
				class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--small<?php echo 'invites' === $active_tab ? ' selected' : ''; ?>"
			>
				<?php esc_html_e( 'Invitations', 'newspack-plugin' ); ?>
				<span class="newspack-ui__badge newspack-ui__badge--secondary newspack-group-subscription--invitations-count"><?php echo esc_html( count( $all_invites ) ); ?></span>
			</button>
		</div>
		<div class="newspack-ui__tabs__content">
			<div
				id="newspack-my-account__group_subscription__panel-members"
				role="tabpanel"
				aria-labelledby="newspack-my-account__group_subscription__tab-members"
				class="newspack-ui__tabs__panel<?php echo 'members' === $active_tab ? ' selected' : ''; ?>"
			>
	<?php if ( empty( $members ) && ! empty( $pending_invites ) ) : ?>
		<p class="newspack-my-account__group_subscription__panel-info">
			<?php esc_html_e( 'Your invitations are still pending. Anyone who accepts will appear here.', 'newspack-plugin' ); ?>
		</p>
	<?php endif; ?>
	<?php
	$render_search_field(
		'members',
		count( $members_by_id ),
		__( 'Search by name or email', 'newspack-plugin' ),
		__( 'Search members', 'newspack-plugin' ),
		/* translators: 1: number of members matching the search, 2: total number of members. */
		_n( 'Showing %1$d of %2$d member', 'Showing %1$d of %2$d members', count( $members_by_id ), 'newspack-plugin' )
	);
	?>
	<table id="newspack-my-account__group_subscription__table-members" class="shop_table newspack-my-account__group_subscription__members newspack-my-account__group_subscription__people">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Member', 'newspack-plugin' ); ?></th>
				<th class="newspack-my-account__group_subscription__wide-only"><?php esc_html_e( 'Role', 'newspack-plugin' ); ?></th>
				<th class="newspack-my-account__group_subscription__wide-only"><?php esc_html_e( 'Member since', 'newspack-plugin' ); ?></th>
				<th class="newspack-my-account__group_subscription__members--actions"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'newspack-plugin' ); ?></span></th>
			</tr>
		</thead>
		<tbody>
		<?php
		foreach ( $managers_and_members as $user_id ) :
			$user = $members_by_id[ $user_id ] ?? null;
			if ( ! $user ) {
				continue;
			}
			// Check membership against the hoisted manager list (which depends only on the
			// subscription) instead of calling user_is_manager() per row, which would re-resolve
			// the managers and group settings every iteration. Apply the same
			// newspack_group_subscription_user_is_manager filter user_is_manager() applies, so the
			// extension point is preserved.
			$is_manager    = (bool) apply_filters( 'newspack_group_subscription_user_is_manager', in_array( $user_id, $managers, true ), $user_id, $subscription );
			$is_owner      = $user_id === $owner_id;
			$display_label = newspack_get_user_display_label( $user );
			$member_role   = $is_manager ? __( 'Manager', 'newspack-plugin' ) : __( 'Member', 'newspack-plugin' );
			if ( $is_owner ) {
				$member_role = $is_owner_seatless ? __( 'Owner (no seat)', 'newspack-plugin' ) : __( 'Owner', 'newspack-plugin' );
			}
			$joined_at = Group_Subscription::get_member_joined_at( $user_id, $subscription );
			if ( ! $joined_at && $is_owner ) {
				$joined_at = (int) $subscription->get_time( 'start' );
			}
			$member_since = $joined_at ? My_Account_Donations::format_timestamp( (int) $joined_at ) : '';
			?>
			<tr data-search-text="<?php echo esc_attr( $display_label . ' ' . sanitize_email( $user->user_email ) ); ?>">
				<td>
					<span class="newspack-my-account__group_subscription__person newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-0">
						<span>
							<strong><?php echo esc_html( $display_label ); ?></strong>
							<?php if ( $user_id === $current_user_id ) : ?>
								<?php esc_html_e( ' (you)', 'newspack-plugin' ); ?>
							<?php endif; ?>
						</span>
						<a class="newspack-ui__link newspack-ui__link--muted newspack-ui__font--xs" href="mailto:<?php echo esc_attr( sanitize_email( $user->user_email ) ); ?>"><?php echo esc_html( sanitize_email( $user->user_email ) ); ?></a>
						<span class="newspack-my-account__group_subscription__narrow-only newspack-ui__font--xs newspack-ui__color-text-gray">
							<?php echo esc_html( $member_role ); ?>
							<?php if ( $member_since ) : ?>
								<span aria-hidden="true">&middot;</span>
								<?php
								/* translators: %s: date the person joined the group */
								echo esc_html( sprintf( __( 'Since %s', 'newspack-plugin' ), $member_since ) );
								?>
							<?php endif; ?>
						</span>
					</span>
				</td>
				<td class="newspack-my-account__group_subscription__wide-only"><?php echo esc_html( $member_role ); ?></td>
				<td class="newspack-my-account__group_subscription__wide-only"><?php echo esc_html( $member_since ? $member_since : '—' ); ?></td>
				<td class="newspack-my-account__group_subscription__members--actions order-actions">
					<?php
					// The owner's row has no actions. A manager row is only actionable by
					// the owner (peer managers are off limits); a manager viewing manages
					// plain members only.
					$show_row_actions = ! $is_owner && $is_manageable && ( $viewer_is_owner || ! $is_manager );
					?>
					<?php if ( $show_row_actions ) : ?>
					<div class="newspack-ui__dropdown">
						<button class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--small newspack-ui__dropdown__toggle newspack-ui__button--icon" aria-expanded="false">
							<?php Newspack_UI_Icons::print_svg( 'more' ); ?>
							<span class="screen-reader-text">
								<?php
								/* translators: %s: name or email of the person in the row */
								echo esc_html( sprintf( __( 'Actions for %s', 'newspack-plugin' ), $display_label ) );
								?>
							</span>
						</button>
							<div class="newspack-ui__dropdown__content">
								<ul>
									<?php if ( $viewer_is_owner ) : ?>
									<li>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
											<input type="hidden" name="action" value="newspack_group_subscription_set_manager_role">
											<input type="hidden" name="subscription_id" value="<?php echo esc_attr( $subscription->get_id() ); ?>">
											<input type="hidden" name="member_id" value="<?php echo esc_attr( $user->ID ); ?>">
											<input type="hidden" name="role" value="<?php echo esc_attr( $is_manager ? 'member' : 'manager' ); ?>">
											<?php wp_nonce_field( Group_Subscription_MyAccount::SET_MANAGER_ROLE_NONCE_ACTION ); ?>
											<button type="submit" class="newspack-ui__button newspack-ui__button--ghost">
												<?php echo esc_html( $is_manager ? __( 'Remove manager', 'newspack-plugin' ) : __( 'Make manager', 'newspack-plugin' ) ); ?>
											</button>
										</form>
									</li>
									<?php endif; ?>
									<li>
										<button
											type="button"
											class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--destructive newspack-my-account__group_subscription__remove-member"
											data-member-id="<?php echo esc_attr( $user->ID ); ?>"
											data-member-name="<?php echo esc_attr( $display_label ); ?>"
										>
											<?php \esc_html_e( 'Remove member', 'newspack-plugin' ); ?>
										</button>
									</li>
								</ul>
							</div>
					</div>
					<?php endif; ?>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<p class="newspack-my-account__group_subscription__panel-info" data-search-empty hidden>
		<?php esc_html_e( 'No members match your search.', 'newspack-plugin' ); ?>
	</p>
			</div><!-- .newspack-ui__tabs__panel (members) -->
			<div
			id="newspack-my-account__group_subscription__panel-invites"
			role="tabpanel"
			aria-labelledby="newspack-my-account__group_subscription__tab-invites"
			class="newspack-ui__tabs__panel<?php echo 'invites' === $active_tab ? ' selected' : ''; ?>"
		>

	<?php if ( empty( $all_invites ) ) : ?>
		<p class="newspack-my-account__group_subscription__panel-info">
			<?php esc_html_e( 'No pending invitations.', 'newspack-plugin' ); ?>
		</p>
	<?php else : ?>
		<?php
		$render_search_field(
			'invites',
			count( $all_invites ),
			__( 'Search by email', 'newspack-plugin' ),
			__( 'Search invitations', 'newspack-plugin' ),
			/* translators: 1: number of invitations matching the search, 2: total number of invitations. */
			_n( 'Showing %1$d of %2$d invitation', 'Showing %1$d of %2$d invitations', count( $all_invites ), 'newspack-plugin' )
		);
		?>
	<table id="newspack-my-account__group_subscription__table-invites" class="shop_table newspack-my-account__group_subscription__invites newspack-my-account__group_subscription__people">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Sent to', 'newspack-plugin' ); ?></th>
				<th class="newspack-my-account__group_subscription__wide-only"><?php esc_html_e( 'Status', 'newspack-plugin' ); ?></th>
				<th class="newspack-my-account__group_subscription__wide-only"><?php esc_html_e( 'Expires', 'newspack-plugin' ); ?></th>
				<th class="newspack-my-account__group_subscription__invites--actions"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'newspack-plugin' ); ?></span></th>
			</tr>
		</thead>
		<tbody>
		<?php
		foreach ( $all_invites as $key => $invite ) :
			$invite_email   = sanitize_email( $invite['email'] );
			$invite_expired = Group_Subscription_Invite::is_invite_expired( $invite );
			$invite_expires = ! empty( $invite['expiration'] ) ? My_Account_Donations::format_timestamp( (int) $invite['expiration'] ) : '';
			ob_start();
			if ( $invite_expired ) {
				My_Account_UI_V1::render_status( 'expired', __( 'Expired', 'newspack-plugin' ) );
			} else {
				My_Account_UI_V1::render_neutral_status( __( 'Pending', 'newspack-plugin' ) );
			}
			$invite_status = trim( (string) ob_get_clean() );
			?>
			<tr data-search-text="<?php echo esc_attr( $invite_email ); ?>">
				<td>
					<span class="newspack-my-account__group_subscription__person newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-0">
						<a href="mailto:<?php echo esc_attr( $invite_email ); ?>"><?php echo esc_html( $invite_email ); ?></a>
						<span class="newspack-my-account__group_subscription__narrow-only newspack-ui__font--xs newspack-ui__color-text-gray">
							<?php echo $invite_status; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Buffered from render_status(), which escapes. ?>
							<?php if ( $invite_expires && ! $invite_expired ) : ?>
								<span aria-hidden="true">&middot;</span>
								<?php
								/* translators: %s: date the invitation expires */
								echo esc_html( sprintf( __( 'Expires %s', 'newspack-plugin' ), $invite_expires ) );
								?>
							<?php endif; ?>
						</span>
					</span>
				</td>
				<td class="newspack-my-account__group_subscription__wide-only"><?php echo $invite_status; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Buffered from render_status(), which escapes. ?></td>
				<td class="newspack-my-account__group_subscription__wide-only"><?php echo esc_html( $invite_expires && ! $invite_expired ? $invite_expires : '—' ); ?></td>
				<td class="newspack-my-account__group_subscription__invites--actions order-actions">
					<div class="newspack-ui__dropdown">
						<button class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--small newspack-ui__dropdown__toggle newspack-ui__button--icon" aria-expanded="false">
							<?php Newspack_UI_Icons::print_svg( 'more' ); ?>
							<span class="screen-reader-text">
								<?php
								/* translators: %s: name or email of the person in the row */
								echo esc_html( sprintf( __( 'Actions for %s', 'newspack-plugin' ), $invite_email ) );
								?>
							</span>
						</button>
						<div class="newspack-ui__dropdown__content">
							<ul>
								<?php if ( $is_active ) : ?>
								<li>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<input type="hidden" name="action" value="newspack_group_subscription_invite">
										<input type="hidden" name="subscription_id" value="<?php echo esc_attr( $subscription->get_id() ); ?>">
										<input type="hidden" name="newspack-group-subscription-invite-email" value="<?php echo esc_attr( $invite_email ); ?>">
										<?php wp_nonce_field( Group_Subscription_MyAccount::INVITE_NONCE_ACTION ); ?>
										<button type="submit" class="newspack-ui__button newspack-ui__button--ghost"><?php \esc_html_e( 'Resend invite', 'newspack-plugin' ); ?></button>
									</form>
								</li>
								<?php endif; ?>
								<li>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<input type="hidden" name="action" value="newspack_group_subscription_cancel_invite">
										<input type="hidden" name="subscription_id" value="<?php echo esc_attr( $subscription->get_id() ); ?>">
										<input type="hidden" name="email" value="<?php echo esc_attr( $invite_email ); ?>">
										<?php wp_nonce_field( Group_Subscription_MyAccount::CANCEL_INVITE_NONCE_ACTION ); ?>
										<button type="submit" class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--destructive"><?php \esc_html_e( 'Cancel invite', 'newspack-plugin' ); ?></button>
									</form>
								</li>
							</ul>
						</div>
					</div>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<p class="newspack-my-account__group_subscription__panel-info" data-search-empty hidden>
		<?php esc_html_e( 'No invitations match your search.', 'newspack-plugin' ); ?>
	</p>
	<?php endif; ?>
			</div><!-- .newspack-ui__tabs__panel (invites) -->
		</div><!-- .newspack-ui__tabs__content -->
	</div><!-- .newspack-ui__tabs -->
<?php endif; // ! $is_completely_empty ?>

	<!-- .newspack-ui__modal: invite by email -->
	<dialog id="newspack-my-account__group_subscription--invite" class="newspack-ui__modal-container">
		<div class="newspack-ui__modal-container__overlay"></div>
		<div class="newspack-ui__modal newspack-ui__modal--small">
			<header class="newspack-ui__modal__header">
				<h2><?php esc_html_e( 'Invite by email', 'newspack-plugin' ); ?></h2>
				<button class="newspack-ui__button newspack-ui__button--icon newspack-ui__button--ghost newspack-ui__modal__close">
					<span class="screen-reader-text"><?php esc_html_e( 'Close', 'newspack-plugin' ); ?></span>
					<?php Newspack_UI_Icons::print_svg( 'close' ); ?>
				</button>
			</header>
			<section class="newspack-ui__modal__content">
				<?php if ( $is_at_limit ) : ?>
					<p>
						<?php
						echo esc_html( Group_Subscription_MyAccount::get_seat_limit_message( $subscription, $current_user_id ) );
						?>
					</p>
				<?php else : ?>
					<?php
					$invite_help = __( 'Enter one address, or several separated by commas, spaces or new lines.', 'newspack-plugin' );
					if ( null !== $seats['free'] && $seats['free'] <= Group_Subscription_Bulk_Invite::MAX_INVITES ) {
						/* translators: %s: number of people who can still be invited */
						$invite_help .= ' ' . sprintf( _n( 'You can invite %s more person.', 'You can invite %s more people.', $seats['free'], 'newspack-plugin' ), number_format_i18n( $seats['free'] ) );
					} else {
						/* translators: %s: the most people one list may invite. */
						$invite_help .= ' ' . sprintf( _n( 'Up to %s person at a time.', 'Up to %s people at a time.', Group_Subscription_Bulk_Invite::MAX_INVITES, 'newspack-plugin' ), number_format_i18n( Group_Subscription_Bulk_Invite::MAX_INVITES ) );
					}
					?>
					<form
						class="newspack-my-account__group_subscription__invite__input"
						method="post"
						action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
						data-error-text="<?php echo esc_attr( __( 'Couldn\'t send the invitations. Try again.', 'newspack-plugin' ) ); ?>"
						data-unfinished-text="<?php echo esc_attr( __( 'The request didn\'t finish, so some invitations may have been sent. Check the Invitations tab before trying again.', 'newspack-plugin' ) ); ?>"
					>
						<input type="hidden" name="action" value="newspack_group_subscription_invite">
						<input type="hidden" name="subscription_id" value="<?php echo esc_attr( $subscription->get_id() ); ?>">
						<?php wp_nonce_field( Group_Subscription_MyAccount::INVITE_NONCE_ACTION ); ?>
						<p>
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
						<p>
							<label for="newspack-group-subscription-invite-email"><?php esc_html_e( 'Email addresses', 'newspack-plugin' ); ?></label>
							<textarea id="newspack-group-subscription-invite-email" name="newspack-group-subscription-invite-email" rows="3" autocomplete="off" required aria-describedby="newspack-group-subscription-invite-email-help newspack-group-subscription-invite-email-error"></textarea>
							<span id="newspack-group-subscription-invite-email-help" class="newspack-ui__helper-text"><?php echo esc_html( $invite_help ); ?></span>
							<span id="newspack-group-subscription-invite-email-error" class="newspack-ui__inline-error newspack-my-account__group_subscription__invite__error hidden" role="alert">
								<?php Newspack_UI::print_notice_icon( 'error' ); ?>
								<span class="newspack-my-account__group_subscription__invite__error-text"></span>
							</span>
						</p>
						<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--align-start newspack-ui__stack--gap-half newspack-my-account__group_subscription__invite__csv">
							<input type="file" class="newspack-my-account__group_subscription__invite__file" accept=".csv,text/csv" hidden>
							<button type="button" class="newspack-ui__link newspack-my-account__group_subscription__invite__upload" aria-describedby="newspack-group-subscription-invite-csv-help"><?php esc_html_e( 'Upload email addresses', 'newspack-plugin' ); ?></button>
							<span id="newspack-group-subscription-invite-csv-help" class="newspack-ui__helper-text newspack-my-account__group_subscription__invite__csv-help"><?php esc_html_e( 'Use a spreadsheet saved as a CSV file, with addresses in the first column.', 'newspack-plugin' ); ?></span>
							<div class="newspack-my-account__group_subscription__invite__file-row hidden">
								<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--align-center newspack-ui__stack--gap-2">
									<span id="newspack-group-subscription-invite-filename" class="newspack-my-account__group_subscription__invite__filename"></span>
									<button type="button" class="newspack-ui__link newspack-my-account__group_subscription__invite__remove-file" aria-describedby="newspack-group-subscription-invite-filename"><?php esc_html_e( 'Remove file', 'newspack-plugin' ); ?></button>
								</div>
							</div>
							<?php /* translators: %s: name of the file attached to the invite form. */ ?>
							<span class="screen-reader-text newspack-my-account__group_subscription__invite__file-status" aria-live="polite" data-template="<?php echo esc_attr( __( '%s attached.', 'newspack-plugin' ) ); ?>"></span>
						</div>
						<button
							type="submit"
							class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide"
							data-single-label="<?php echo esc_attr( __( 'Send invitation', 'newspack-plugin' ) ); ?>"
							data-several-label="<?php echo esc_attr( __( 'Send invitations', 'newspack-plugin' ) ); ?>"
						><span><?php esc_html_e( 'Send invitation', 'newspack-plugin' ); ?></span></button>
					</form>
					<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-5 newspack-my-account__group_subscription__invite__result hidden" tabindex="-1">
						<div class="newspack-ui__notice newspack-ui__notice--warning newspack-my-account__group_subscription__invite__outcome">
							<?php Newspack_UI::print_notice_icon( 'warning' ); ?>
							<p class="newspack-ui__spacing-top--0 newspack-ui__spacing-bottom--0"></p>
						</div>
						<a href="<?php echo esc_url( add_query_arg( 'activeTab', 'invites', remove_query_arg( My_Account_Flash_Notice::QUERY_ARG ) ) ); ?>" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide newspack-my-account__group_subscription__invite__done"><?php esc_html_e( 'Done', 'newspack-plugin' ); ?></a>
					</div>
				<?php endif; ?>
			</section>
		</div>
	</dialog>

	<!-- .newspack-ui__modal: regenerate invite link -->
	<dialog id="newspack-my-account__group_subscription--confirm-regenerate-link" class="newspack-ui__modal-container">
		<div class="newspack-ui__modal-container__overlay"></div>
		<div class="newspack-ui__modal newspack-ui__modal--small">
				<header class="newspack-ui__modal__header">
					<h2><?php esc_html_e( 'Regenerate invite link', 'newspack-plugin' ); ?></h2>

					<button class="newspack-ui__button newspack-ui__button--icon newspack-ui__button--ghost newspack-ui__modal__close">
						<span class="screen-reader-text"><?php esc_html_e( 'Close', 'newspack-plugin' ); ?></span>
						<?php Newspack_UI_Icons::print_svg( 'close' ); ?>
					</button>
				</header>

				<section class="newspack-ui__modal__content">
						<p>
							<?php
							/* translators: %s: lowercase singular group label. */
							echo esc_html( sprintf( __( 'Any invite link for this %s will stop working. You\'ll get a new link to share, and anyone who hasn\'t joined yet will need the new link.', 'newspack-plugin' ), $group_label_lower ) );
							?>
						</p>

						<button type="button" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide newspack-my-account__group_subscription__invite-link__regenerate" data-error-text="<?php echo esc_attr( __( 'Couldn\'t regenerate. Try again.', 'newspack-plugin' ) ); ?>"><span><?php esc_html_e( 'Regenerate link', 'newspack-plugin' ); ?></span></button>
						<button type="button" class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--wide newspack-ui__modal__close"><?php esc_html_e( 'Cancel', 'newspack-plugin' ); ?></button>
				</section>
			</div><!-- .newspack-ui__modal__small -->
	</dialog>

	<!-- .newspack-ui__modal: confirm remove member -->
	<?php
	$remove_member_title = sprintf(
		/* translators: %s: lowercase singular group label. */
		__( 'Remove %s member', 'newspack-plugin' ),
		$group_label_lower
	);
	?>
	<dialog id="newspack-my-account__group_subscription--confirm-remove-member" class="newspack-ui__modal-container">
		<div class="newspack-ui__modal-container__overlay"></div>
		<div class="newspack-ui__modal newspack-ui__modal--small">
				<header class="newspack-ui__modal__header">
					<h2><?php echo esc_html( $remove_member_title ); ?></h2>

					<button class="newspack-ui__button newspack-ui__button--icon newspack-ui__button--ghost newspack-ui__modal__close">
						<span class="screen-reader-text"><?php esc_html_e( 'Close', 'newspack-plugin' ); ?></span>
						<?php Newspack_UI_Icons::print_svg( 'close' ); ?>
					</button>
				</header>

				<form class="newspack-ui__modal__content" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<p>
						<?php
						echo wp_kses(
							sprintf(
								/* translators: 1: member's display name or email placeholder span, 2: lowercase singular group label. */
								__( '%1$s will immediately lose access to this %2$s. You can re-invite them later if you change your mind.', 'newspack-plugin' ),
								'<span data-member-name></span>',
								esc_html( $group_label_lower )
							),
							[ 'span' => [ 'data-member-name' => true ] ]
						);
						?>
					</p>
					<input type="hidden" name="action" value="newspack_group_subscription_remove_member">
					<input type="hidden" name="subscription_id" value="<?php echo esc_attr( $subscription->get_id() ); ?>">
					<input type="hidden" name="member_id" value="" data-remove-member-id>
					<?php wp_nonce_field( Group_Subscription_MyAccount::REMOVE_MEMBER_NONCE_ACTION ); ?>
					<button type="submit" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide newspack-ui__button--destructive">
						<span><?php esc_html_e( 'Remove member', 'newspack-plugin' ); ?></span>
					</button>
					<button type="button" class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--wide newspack-ui__modal__close">
						<?php esc_html_e( 'Cancel', 'newspack-plugin' ); ?>
					</button>
				</form>
			</div><!-- .newspack-ui__modal__small -->
	</dialog>

	<?php if ( $viewer_is_owner && $is_manageable && ! $is_owner_seatless ) : ?>
	<!-- .newspack-ui__modal: give up the owner's seat -->
	<dialog id="newspack-my-account__group_subscription--confirm-give-up-seat" class="newspack-ui__modal-container">
		<div class="newspack-ui__modal-container__overlay"></div>
		<div class="newspack-ui__modal newspack-ui__modal--small">
				<header class="newspack-ui__modal__header">
					<h2><?php esc_html_e( 'Give up your seat', 'newspack-plugin' ); ?></h2>

					<button class="newspack-ui__button newspack-ui__button--icon newspack-ui__button--ghost newspack-ui__modal__close">
						<span class="screen-reader-text"><?php esc_html_e( 'Close', 'newspack-plugin' ); ?></span>
						<?php Newspack_UI_Icons::print_svg( 'close' ); ?>
					</button>
				</header>

				<form class="newspack-ui__modal__content" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: lowercase singular group label. */
								__( 'You\'ll lose the access this %s gives you, and you\'ll still manage it. You can take a seat again while one is free.', 'newspack-plugin' ),
								$group_label_lower
							)
						);
						?>
					</p>
					<input type="hidden" name="action" value="<?php echo esc_attr( Group_Subscription_MyAccount::SET_OWNER_SEAT_NONCE_ACTION ); ?>">
					<input type="hidden" name="subscription_id" value="<?php echo esc_attr( $subscription->get_id() ); ?>">
					<input type="hidden" name="seat" value="give_up">
					<?php wp_nonce_field( Group_Subscription_MyAccount::SET_OWNER_SEAT_NONCE_ACTION ); ?>
					<button type="submit" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide newspack-ui__button--destructive">
						<span><?php esc_html_e( 'Give up my seat', 'newspack-plugin' ); ?></span>
					</button>
					<button type="button" class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--wide newspack-ui__modal__close">
						<?php esc_html_e( 'Cancel', 'newspack-plugin' ); ?>
					</button>
				</form>
			</div><!-- .newspack-ui__modal__small -->
	</dialog>
	<?php endif; ?>

	<!-- .newspack-ui__modal: disable invite link -->
	<dialog id="newspack-my-account__group_subscription--confirm-disable-link" class="newspack-ui__modal-container">
		<div class="newspack-ui__modal-container__overlay"></div>
		<div class="newspack-ui__modal newspack-ui__modal--small">
				<header class="newspack-ui__modal__header">
					<h2><?php esc_html_e( 'Disable invite link', 'newspack-plugin' ); ?></h2>

					<button class="newspack-ui__button newspack-ui__button--icon newspack-ui__button--ghost newspack-ui__modal__close">
						<span class="screen-reader-text"><?php esc_html_e( 'Close', 'newspack-plugin' ); ?></span>
						<?php Newspack_UI_Icons::print_svg( 'close' ); ?>
					</button>
				</header>

				<section class="newspack-ui__modal__content">
						<p>
							<?php
							/* translators: %s: lowercase singular group label. */
							echo esc_html( sprintf( __( 'Any invite link for this %s will stop working, and people who haven\'t joined yet won\'t be able to use it. You can create a new link any time.', 'newspack-plugin' ), $group_label_lower ) );
							?>
						</p>

						<button type="button" class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--wide newspack-ui__button--destructive newspack-my-account__group_subscription__invite-link__disable" data-error-text="<?php echo esc_attr( __( 'Couldn\'t disable. Try again.', 'newspack-plugin' ) ); ?>"><span><?php esc_html_e( 'Disable link', 'newspack-plugin' ); ?></span></button>
						<button type="button" class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--wide newspack-ui__modal__close"><?php esc_html_e( 'Cancel', 'newspack-plugin' ); ?></button>
				</section>
			</div><!-- .newspack-ui__modal__small -->
	</dialog>
</div>
