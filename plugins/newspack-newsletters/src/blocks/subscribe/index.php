<?php
/**
 * Newspack Blocks.
 *
 * @package Newspack
 */

namespace Newspack_Newsletters\Blocks\Subscribe;

defined( 'ABSPATH' ) || exit;

const FORM_ACTION = 'newspack_newsletters_subscribe';

/**
 * Keys permitted in the block's JSON response.
 *
 * Governs the success branch only. That response is assembled from the ESP's
 * contact record, so anything not named here would ship the provider's stored
 * fields to the caller. The failure branch builds `compact( 'message' )` by hand
 * below and never consults this list, which is why `message` is absent here: on
 * the branch this list governs, the only thing that could supply it is the
 * provider record it exists to bound, and view.js renders the block's own
 * success message rather than the response's.
 *
 * Every entry is produced on that branch by this file, except `verified` and
 * `verification_nonce`, which come from newspack-plugin's
 * `\Newspack\Reader_Activation::get_verification_payload()` and are merged in
 * wholesale — so a key added on that side needs an entry here before it can
 * reach the caller.
 *
 * `src/blocks/subscribe/view.js` is the consumer, and removing an entry it reads
 * breaks the front end silently. A key it does *not* read is not thereby safe to
 * add: what this list manages is what leaves the server, not what the front end
 * happens to use.
 */
const RESPONSE_KEYS = [
	'newspack_newsletters_subscribed',
	FORM_ACTION,
	'metadata',
	'registered',
	'verified',
	'verification_nonce',
	'email',
];

/**
 * Keys permitted inside the response's `metadata` member.
 *
 * Bounded for the same reason as RESPONSE_KEYS: allowlisting `metadata` as a
 * whole would leave the response closed at the top level and open one level
 * down.
 *
 * This list is what the block itself may emit, not what view.js reads — the two
 * differ, and applying the narrower rule would wrongly delete entries.
 * `current_page_url` and `status` are built here (see the $metadata literal
 * below) and read by no front-end code. `gate_post_id` arrives as a hidden
 * input that newspack-plugin's content gate (`src/content-gate/gate.js`) adds
 * to every form inside a gate; the handler copies it into $metadata so
 * view.js can put it on the reader_registered / newsletter_signup events.
 */
const METADATA_KEYS = [
	'current_page_url',
	'newspack_popup_id',
	'newsletters_subscription_method',
	'status',
	'registration_method',
	'registered',
	'gate_post_id',
];

/**
 * Register block from metadata.
 */
function register_block() {
	register_block_type_from_metadata(
		__DIR__ . '/block.json',
		array(
			'render_callback' => __NAMESPACE__ . '\\render_block',
		)
	);
}
add_action( 'init', __NAMESPACE__ . '\\register_block' );

/**
 * Enqueue front-end scripts.
 */
function enqueue_scripts() {
	$handle = 'newspack-newsletters-subscribe-block';
	\wp_enqueue_style(
		$handle,
		plugins_url( '../../../dist/subscribeBlock.css', __FILE__ ),
		[],
		filemtime( NEWSPACK_NEWSLETTERS_PLUGIN_FILE . 'dist/subscribeBlock.css' )
	);

	$use_captcha  = method_exists( '\Newspack\Recaptcha', 'can_use_captcha' ) && \Newspack\Recaptcha::can_use_captcha();
	$dependencies = [];
	if ( $use_captcha ) {
		$dependencies[] = \Newspack\Recaptcha::SCRIPT_HANDLE;
	}

	\wp_enqueue_script(
		$handle,
		plugins_url( '../../../dist/subscribeBlock.js', __FILE__ ),
		$dependencies,
		filemtime( NEWSPACK_NEWSLETTERS_PLUGIN_FILE . 'dist/subscribeBlock.js' ),
		true
	);
	\wp_localize_script(
		$handle,
		'newspack_newsletters_subscribe_block',
		[
			'recaptcha_error' => __( 'Error loading the reCaptcha library.', 'newspack-newsletters' ),
			'invalid_email'   => __( 'Please enter a valid email address', 'newspack-newsletters' ),
		]
	);
	\wp_script_add_data( $handle, 'async', true );
	\wp_script_add_data( $handle, 'amp-plus', true );
}

/**
 * Generate a unique ID for each subscription form.
 *
 * The ID for each form instance is unique only for each page render.
 * The main intent is to be able to pass this ID to analytics so we
 * can identify what type of form it is, so the ID doesn't need to be
 * predictable nor consistent across page renders.
 *
 * @return string A unique ID string to identify the form.
 */
function get_form_id() {
	return \wp_unique_id( 'newspack-subscribe-' );
}

/**
 * Render a honeypot field to guard against bot form submissions. Note that
 * this field is named `email` to hopefully catch more bots who might be
 * looking for such fields, where as the "real" field is named "npe".
 *
 * Not rendered if reCAPTCHA is enabled as it's a superior spam protection.
 *
 * @param string $placeholder Placeholder text to render in the field.
 */
function render_honeypot_field( $placeholder = '' ) {
	if ( method_exists( 'Newspack\Recaptcha', 'can_use_captcha' ) && \Newspack\Recaptcha::can_use_captcha() ) {
		return;
	}

	if ( empty( $placeholder ) ) {
		$placeholder = __( 'Your email address', 'newspack-newsletters' );
	}
	?>
	<input class="nphp" tabindex="-1" aria-hidden="true" name="email" type="email" autocomplete="off" placeholder="<?php echo \esc_attr( $placeholder ); ?>" />
	<?php
}

/**
 * The most columns the Modern Grid style may show its lists in.
 *
 * @param array $attrs Block attributes.
 *
 * @return int 2 to 4, or 0 for Auto, when the grid picks the count from its width.
 */
function get_list_columns( $attrs ) {
	if ( empty( $attrs['className'] ) || ! preg_match( '/(^|\s)is-style-modern--grid(\s|$)/', (string) $attrs['className'] ) ) {
		return 0;
	}
	$columns = isset( $attrs['listColumns'] ) && is_scalar( $attrs['listColumns'] ) ? filter_var( $attrs['listColumns'], FILTER_VALIDATE_INT ) : false;
	return is_int( $columns ) && 2 <= $columns && 4 >= $columns ? $columns : 0;
}

/**
 * Whether the block uses the Legacy style.
 *
 * @param array $attrs Block attributes.
 *
 * @return bool
 */
function is_legacy_style( $attrs ) {
	return ! empty( $attrs['className'] ) && (bool) preg_match( '/(^|\s)is-style-legacy(\s|$)/', (string) $attrs['className'] );
}

/**
 * Print the marker that labels a list as premium.
 *
 * Every premium list gets it, for readers with and without access, so the two
 * kinds of list can be told apart. An empty label hides it. Each premium row
 * prints it twice, by the title and by the checkbox: Modern Grid shows the
 * second copy and the other styles show the first. Legacy, whose type comes from
 * the theme, gets the label as plain text after the title instead.
 *
 * @param array $attrs      Block attributes.
 * @param bool  $decorative Whether this copy repeats a badge screen readers already announce.
 */
function render_premium_badge( $attrs, $decorative = false ) {
	$label = isset( $attrs['showPremiumLabel'] ) ? trim( (string) $attrs['showPremiumLabel'] ) : '';
	if ( '' === $label ) {
		return;
	}
	if ( is_legacy_style( $attrs ) ) {
		if ( ! $decorative ) {
			/* translators: %s: label marking a premium list, such as "Premium". */
			echo ' <span class="list-premium-label">' . \esc_html( sprintf( __( '(%s)', 'newspack-newsletters' ), $label ) ) . '</span>';
		}
		return;
	}
	?>
	<span class="newspack-ui__badge newspack-ui__badge--secondary"<?php echo $decorative ? ' aria-hidden="true"' : ''; ?>><?php echo \esc_html( $label ); ?></span>
	<?php
}

/**
 * Whether the block shows each list's category and frequency.
 *
 * Legacy takes its look from the theme and keeps to a title and a description.
 *
 * @param array $attrs Block attributes.
 *
 * @return bool
 */
function shows_list_details( $attrs ) {
	return ! empty( $attrs['displayListDetails'] ) && ! is_legacy_style( $attrs );
}

/**
 * Print a list's category, above its title.
 *
 * @param array $list  List configuration, as in the lists config.
 * @param array $attrs Block attributes.
 */
function render_list_category( $list, $attrs ) {
	$category = isset( $list['category'] ) ? trim( (string) $list['category'] ) : '';
	if ( '' === $category || ! shows_list_details( $attrs ) ) {
		return;
	}
	?>
	<span class="list-category"><?php echo \esc_html( $category ); ?></span>
	<?php
}

/**
 * Print how often a list is sent, as a badge beside its title.
 *
 * @param array $list  List configuration, as in the lists config.
 * @param array $attrs Block attributes.
 */
function render_list_frequency( $list, $attrs ) {
	$frequency = isset( $list['frequency'] ) ? trim( (string) $list['frequency'] ) : '';
	if ( '' === $frequency || ! shows_list_details( $attrs ) ) {
		return;
	}
	?>
	<span class="list-frequency"><span class="newspack-ui__badge newspack-ui__badge--outline"><?php echo \esc_html( $frequency ); ?></span></span>
	<?php
}

/**
 * The submit button's label for a number of selected lists.
 *
 * @param array $attrs Block attributes.
 * @param int   $count Number of selected lists.
 *
 * @return string
 */
function get_button_label( $attrs, $count ) {
	$label = (string) $attrs['label'];
	if ( empty( $attrs['showSelectedCount'] ) ) {
		return $label;
	}
	if ( '' === trim( $label ) ) {
		$label = __( 'Sign up', 'newspack-newsletters' );
	}
	if ( $count < 1 ) {
		return $label;
	}
	return sprintf(
		/* translators: 1: the form's button label, such as "Sign up". 2: how many newsletters the reader has selected. Reads as "Sign up to 3". */
		_n( '%1$s to %2$s', '%1$s to %2$s', $count, 'newspack-newsletters' ),
		$label,
		\number_format_i18n( $count )
	);
}

/**
 * The line saying how many lists are selected.
 *
 * @param int $count Number of selected lists.
 *
 * @return string
 */
function get_selected_status( $count ) {
	if ( $count < 1 ) {
		return __( 'No newsletters selected', 'newspack-newsletters' );
	}
	return sprintf(
		/* translators: %s: how many newsletters the reader has selected. */
		_n( '%s newsletter selected', '%s newsletters selected', $count, 'newspack-newsletters' ),
		\number_format_i18n( $count )
	);
}

/**
 * Every label a text takes as the reader selects lists, indexed by how many are selected.
 *
 * Built here so the view script needs no translations of its own.
 *
 * @param callable $build Builds the label for a count.
 * @param int      $total Number of lists the reader can select.
 *
 * @return string[]
 */
function get_labels_by_count( $build, $total ) {
	return array_map( $build, range( 0, max( 0, (int) $total ) ) );
}

/**
 * Render a list the reader can see but can't sign up for.
 *
 * The row's checkbox is disabled and has no name or value, so nothing in the
 * markup can be submitted and the list's ID is never printed.
 *
 * @param array  $list        List configuration, as in the lists config.
 * @param array  $attrs       Block attributes.
 * @param string $checkbox_id ID for the row's checkbox. Must not contain the list's ID.
 */
function render_gated_list_item( $list, $attrs, $checkbox_id ) {
	?>
	<li class="is-gated">
		<span class="list-checkbox">
			<?php render_premium_badge( $attrs, true ); ?>
			<input type="checkbox" id="<?php echo \esc_attr( $checkbox_id ); ?>" disabled />
		</span>
		<span class="list-details">
			<label class="list-label" for="<?php echo \esc_attr( $checkbox_id ); ?>">
				<?php render_list_category( $list, $attrs ); ?>
				<span class="list-title">
					<?php echo \esc_html( $list['title'] ); ?>
					<?php render_list_frequency( $list, $attrs ); ?>
					<?php render_premium_badge( $attrs ); ?>
				</span>
				<?php if ( $attrs['displayDescription'] ) : ?>
					<span class="list-description"><?php echo nl2br( \esc_html( $list['description'] ) ); ?></span>
				<?php endif; ?>
			</label>
		</span>
	</li>
	<?php
}

/**
 * Work out which of the block's lists to render for the current reader.
 *
 * @param array $attrs Block attributes.
 *
 * @return array|null {
 *     Null when the block has nothing to render.
 *
 *     @type array[]  $config     The lists config from get_lists_config(), keyed by public ID.
 *     @type string[] $accessible Public IDs of the block's lists the reader can sign up for.
 *     @type array[]  $gated      The block's lists the reader may see but not join, keyed by public ID.
 *     @type string[] $order      Public IDs in the order their rows render.
 *     @type bool[]   $premium    True for each list an access gate restricts, whether or not this reader gets past it, keyed by public ID.
 * }
 */
function get_block_lists( $attrs ) {
	$list_config = \Newspack_Newsletters_Subscription::get_lists_config();
	if ( \is_wp_error( $list_config ) ) {
		return null;
	}
	$show_premium = ! empty( $attrs['showPremium'] );
	if ( empty( $list_config ) && ! $show_premium ) {
		return null;
	}
	$accessible = array_values( array_intersect( $attrs['lists'], array_keys( $list_config ) ) );
	$offered    = $accessible;

	if ( ! empty( $list_config ) ) {
		/**
		 * Filters the lists that are about to be displayed in the Subscription block
		 *
		 * Removing a list here tells the block the reader can't join it. With
		 * `showPremium` on, a removed list that is gated (see
		 * `newspack_newsletters_subscription_list_gates`) shows as a premium row the
		 * reader can see but not join.
		 *
		 * @param array $available_lists The lists that are about to be displayed.
		 * @param array $attrs           Block attributes.
		 */
		$accessible = apply_filters( 'newspack_newsletters_subscription_block_available_lists', $accessible, $attrs );
	}

	// A list is premium when an access gate restricts it, whether or not this
	// reader gets past the gate. The gate map says which lists those are, and an
	// entry counts only when it holds at least one gate, as in the editor.
	$premium = [];
	foreach ( \Newspack_Newsletters_Blocks::get_list_gates() as $premium_id => $list_gates ) {
		if ( is_array( $list_gates ) && ! empty( $list_gates ) ) {
			$premium[ $premium_id ] = true;
		}
	}

	// The gated lists are the premium ones the reader can't join. Access Control
	// withholds those from the filtered config, so they are the premium lists the
	// unfiltered read has and the filtered one lacks. Woo Memberships leaves them
	// in the config and removes them from the block's available lists instead,
	// except when its "Hide completely" mode drops a list a rule names directly
	// (see Woocommerce_Memberships::filter_list_gates()). With either plugin the
	// access check stays the only judge. A list no gate reports stays hidden,
	// whatever removed it: showing its title here would undo that.
	$gated = [];
	if ( $show_premium ) {
		$all_lists = \Newspack_Newsletters_Subscription::get_unfiltered_lists_config();
		$hidden    = \is_wp_error( $all_lists ) ? [] : array_diff_key( $all_lists, $list_config );
		$removed   = array_diff( array_map( 'strval', $offered ), array_map( 'strval', $accessible ) );
		foreach ( $attrs['lists'] as $list_id ) {
			if ( ! isset( $premium[ $list_id ] ) ) {
				continue;
			}
			if ( isset( $hidden[ $list_id ] ) ) {
				$gated[ $list_id ] = $hidden[ $list_id ];
			} elseif ( in_array( (string) $list_id, $removed, true ) ) {
				$gated[ $list_id ] = $list_config[ $list_id ];
			}
		}
	}

	if ( empty( $accessible ) && empty( $gated ) ) {
		return null;
	}

	$order = $accessible;
	if ( ! empty( $gated ) ) {
		$accessible_ids = array_map( 'strval', $accessible );
		$order          = array_values(
			array_filter(
				$attrs['lists'],
				function ( $list_id ) use ( $accessible_ids, $gated ) {
					return in_array( (string) $list_id, $accessible_ids, true ) || isset( $gated[ $list_id ] );
				}
			)
		);
		// A callback on the filter above can add a list the attribute doesn't name.
		// The rows follow the attribute, so without this that list would render with
		// showPremium off and vanish with it on.
		$ordered_ids = array_map( 'strval', $order );
		foreach ( $accessible as $list_id ) {
			if ( ! in_array( (string) $list_id, $ordered_ids, true ) ) {
				$order[]       = $list_id;
				$ordered_ids[] = (string) $list_id;
			}
		}
	}

	return [
		'config'     => $list_config,
		'accessible' => $accessible,
		'gated'      => $gated,
		'order'      => $order,
		'premium'    => $premium,
	];
}

/**
 * Render Registration Block.
 *
 * @param array[] $attrs Block attributes.
 */
function render_block( $attrs ) {
	$lists = get_block_lists( $attrs );
	if ( null === $lists ) {
		return;
	}

	// Enqueue scripts.
	enqueue_scripts();

	return render_form( $attrs, $lists );
}

/**
 * Render the block's markup.
 *
 * Separate from render_block() so the markup can be tested without the built
 * assets that enqueue_scripts() reads.
 *
 * @param array $attrs Block attributes.
 * @param array $lists The block's lists, from get_block_lists().
 *
 * @return string
 */
function render_form( $attrs, $lists ) {
	$default_attrs = [
		'placeholder'         => __( 'Your email address', 'newspack-newsletters' ),
		'emailLabel'          => __( 'Email address', 'newspack-newsletters' ),
		'namePlaceholder'     => __( 'Your name', 'newspack-newsletters' ),
		'nameLabel'           => __( 'Name', 'newspack-newsletters' ),
		'lastNamePlaceholder' => __( 'Your last name', 'newspack-newsletters' ),
		'lastNameLabel'       => __( 'Last name', 'newspack-newsletters' ),
	];
	foreach ( $default_attrs as $key => $value ) {
		if ( empty( $attrs[ $key ] ) ) {
			$attrs[ $key ] = $value;
		}
	}

	$list_config     = $lists['config'];
	$available_lists = $lists['accessible'];
	$block_id        = \wp_rand( 0, 99999 );
	$subscribed      = false;
	$message         = '';
	$is_email_error  = false;
	$email           = '';
	$list_map        = array_flip( array_keys( $list_config ) );
	$gated_lists     = $lists['gated'];
	$premium_lists   = $lists['premium'] ?? [];
	$show_list_ui    = 1 < count( $available_lists ) || ! empty( $gated_lists );

	$provider = \Newspack_Newsletters::get_service_provider();

	if ( \is_user_logged_in() ) {
		$email = \wp_get_current_user()->user_email;
	} elseif ( class_exists( '\Newspack\Reader_Activation' ) ) {
		try {
			if ( \Newspack\Reader_Activation::is_enabled() ) {
				$email = \Newspack\Reader_Activation::get_auth_intention_value();
			}
		} catch ( \Throwable $th ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Fail silently.
		}
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended
	if ( isset( $_REQUEST['newspack_newsletters_subscribed'] ) ) {
		$subscribed = \absint( $_REQUEST['newspack_newsletters_subscribed'] );
		if ( ! $subscribed && isset( $_REQUEST['message'] ) ) {
			$error_code     = \sanitize_text_field( \wp_unslash( $_REQUEST['message'] ) );
			$message        = get_error_message( $error_code );
			$is_email_error = 'invalid_email' === $error_code;
		}
		if ( isset( $_REQUEST['npe'] ) ) {
			$email = \sanitize_text_field( \wp_unslash( $_REQUEST['npe'] ) );
		}
		if ( isset( $_REQUEST['lists'] ) && is_array( $_REQUEST['lists'] ) ) {
			$list_map = array_flip( array_map( 'sanitize_text_field', $_REQUEST['lists'] ) );
		}
	}

	// Handle checkbox checked state.
	if ( isset( $attrs['listsCheckboxes'] ) ) {
		foreach ( $list_map as $list_id => $list_index ) {
			if ( isset( $attrs['listsCheckboxes'][ $list_id ] ) && false === $attrs['listsCheckboxes'][ $list_id ] ) {
				unset( $list_map[ $list_id ] );
			}
		}
	}

	$selectable_ids = [];
	if ( $show_list_ui ) {
		foreach ( $lists['order'] as $list_id ) {
			if ( ! isset( $gated_lists[ $list_id ] ) && isset( $list_config[ $list_id ] ) ) {
				$selectable_ids[] = $list_id;
			}
		}
	}
	$selected_count = count( array_intersect_key( array_flip( $selectable_ids ), $list_map ) );
	$use_select_all = ! empty( $attrs['showSelectAll'] ) && 1 < count( $selectable_ids );
	$use_count      = ! empty( $attrs['showSelectedCount'] ) && ! empty( $selectable_ids );
	$list_ui_id     = sprintf( 'newspack-newsletters-%s-lists', $block_id );
	$button_label   = $use_count ? get_button_label( $attrs, $selected_count ) : $attrs['label'];

	$display_input_label = ! empty( $attrs['displayInputLabels'] );
	$email_label         = $display_input_label ? $attrs['emailLabel'] : '';
	$input_id            = sprintf( 'newspack-newsletters-subscribe-block-input-%s', $block_id );

	// After-subscribe redirect config. Mirrors the Checkout Button block's
	// afterSuccess* attributes; the Continue button + redirect are wired up on
	// the front end in view.js (see the success branch of form.endFlow).
	$after_success_behavior = $attrs['afterSuccessBehavior'] ?? '';
	$after_success_url      = $attrs['afterSuccessURL'] ?? '';
	$after_success_label    = $attrs['afterSuccessButtonLabel'] ?? '';
	$list_columns           = get_list_columns( $attrs );
	// phpcs:enable
	ob_start();
	?>
	<div
		class="wp-block-newspack-newsletters-subscribe newspack-newsletters-subscribe <?php echo esc_attr( get_block_classes( $attrs ) ); ?>"
		data-success-message="<?php echo \esc_attr( $attrs['successMessage'] ); ?>"
		<?php if ( $list_columns ) : ?>
			style="<?php echo \esc_attr( '--newspack-newsletters-grid-columns: ' . $list_columns ); ?>"
		<?php endif; ?>
		<?php if ( $after_success_behavior ) : ?>
			data-after-success-behavior="<?php echo \esc_attr( $after_success_behavior ); ?>"
			<?php // The redirect URL is escaped with esc_url() rather than the Checkout Button's esc_attr(): it strips javascript:/data: schemes and only ever feeds window.location.href. This intentionally diverges from strict parity — esc_url() rewrites a schemeless relative path without a leading slash (e.g. "foo/bar" → "http://foo/bar"), so publishers should use a leading slash ("/foo/bar") or an absolute URL for a same-site destination. ?>
			data-after-success-url="<?php echo \esc_url( $after_success_url ); ?>"
			data-after-success-label="<?php echo \esc_attr( $after_success_label ); ?>"
		<?php endif; ?>
		<?php if ( $subscribed ) : ?>
			data-status="200"
		<?php elseif ( $message ) : ?>
			data-status="400"
		<?php endif; ?>
	>
		<?php if ( ! $subscribed && empty( $available_lists ) ) : ?>
			<?php // Nothing here can be signed up for, so there is no form. view.js skips a block without one. ?>
			<div class="newspack-newsletters-lists">
				<ul>
					<?php
					$gated_index = 0;
					foreach ( $gated_lists as $gated_list ) {
						render_gated_list_item( $gated_list, $attrs, sprintf( 'newspack-newsletters-%s-gated-list-%d', $block_id, $gated_index++ ) );
					}
					?>
				</ul>
			</div>
		<?php elseif ( ! $subscribed ) : ?>
			<form id="<?php echo esc_attr( get_form_id() ); ?>" data-newspack-recaptcha="newspack_newsletter_signup">
				<input type="hidden" name="<?php echo esc_attr( FORM_ACTION ); ?>" value="1" />
				<?php
				/**
				 * Action to add custom fields before the form fields of the Newsletter Subscription block.
				 *
				 * @param array $attrs Block attributes.
				 */
				do_action( 'newspack_newsletters_subscribe_block_before_form_fields', $attrs );
				?>
				<?php if ( $show_list_ui ) : ?>
					<div class="newspack-newsletters-lists">
						<?php if ( $use_select_all || $use_count ) : ?>
							<div class="newspack-newsletters-lists__toolbar">
								<p
									class="newspack-newsletters-lists__status<?php echo $use_count ? '' : ' newspack-newsletters-lists__status--hidden'; ?>"
									role="status"
									data-labels="<?php echo \esc_attr( \wp_json_encode( get_labels_by_count( __NAMESPACE__ . '\get_selected_status', count( $selectable_ids ) ) ) ); ?>"
								><?php echo \esc_html( get_selected_status( $selected_count ) ); ?></p>
								<?php if ( $use_select_all ) : ?>
									<button
										type="button"
										class="newspack-newsletters-lists__select-all newspack-newsletters-lists__select-all--pending"
										aria-controls="<?php echo \esc_attr( $list_ui_id ); ?>"
										data-select-label="<?php echo \esc_attr__( 'Select all', 'newspack-newsletters' ); ?>"
										data-clear-label="<?php echo \esc_attr__( 'Clear all', 'newspack-newsletters' ); ?>"
									><?php echo count( $selectable_ids ) === $selected_count ? \esc_html__( 'Clear all', 'newspack-newsletters' ) : \esc_html__( 'Select all', 'newspack-newsletters' ); ?></button>
								<?php endif; ?>
							</div>
						<?php endif; ?>
						<ul<?php echo $use_select_all ? ' id="' . \esc_attr( $list_ui_id ) . '"' : ''; ?>>
						<?php
						$gated_index = 0;
						foreach ( $lists['order'] as $list_id ) :
							if ( isset( $gated_lists[ $list_id ] ) ) {
								render_gated_list_item( $gated_lists[ $list_id ], $attrs, sprintf( 'newspack-newsletters-%s-gated-list-%d', $block_id, $gated_index++ ) );
								continue;
							}
							if ( ! isset( $list_config[ $list_id ] ) ) {
								continue;
							}
							$list        = $list_config[ $list_id ];
							$checkbox_id = sprintf( 'newspack-newsletters-%s-list-checkbox-%s', $block_id, $list_id );
							?>
							<li>
								<span class="list-checkbox">
									<?php
									if ( isset( $premium_lists[ $list_id ] ) ) {
										render_premium_badge( $attrs, true );
									}
									?>
									<input
										type="checkbox"
										name="lists[]"
										value="<?php echo \esc_attr( $list_id ); ?>"
										id="<?php echo \esc_attr( $checkbox_id ); ?>"
										<?php if ( isset( $list_map[ $list_id ] ) ) : ?>
											checked
										<?php endif; ?>
									/>
								</span>
								<span class="list-details">
									<label for="<?php echo \esc_attr( $checkbox_id ); ?>">
										<?php render_list_category( $list, $attrs ); ?>
										<span class="list-title">
											<?php echo \esc_html( $list['title'] ); ?>
											<?php
											render_list_frequency( $list, $attrs );
											if ( isset( $premium_lists[ $list_id ] ) ) {
												render_premium_badge( $attrs );
											}
											?>
										</span>
										<?php if ( $attrs['displayDescription'] ) : ?>
											<span class="list-description"><?php echo nl2br( \esc_html( $list['description'] ) ); ?></span>
										<?php endif; ?>
									</label>
								</span>
							</li>
						<?php endforeach; ?>
					</ul>
					</div>
				<?php else : ?>
					<input type="hidden" name="lists[]" value="<?php echo \esc_attr( $available_lists[0] ); ?>" />
				<?php endif; ?>
				<?php
				if ( $attrs['displayNameField'] ) :
					$name_label            = $attrs['nameLabel'];
					$name_placeholder      = $attrs['namePlaceholder'];
					$last_name_label       = $attrs['lastNameLabel'];
					$last_name_placeholder = $attrs['lastNamePlaceholder'];
					$display_last_name     = $attrs['displayLastNameField'];
					?>
					<div class="newspack-newsletters-name-input">

						<div class="newspack-newsletters-name-input-item">
							<?php if ( $display_input_label ) : ?>
								<label for="<?php echo \esc_attr( $input_id . '-name' ); ?>"><?php echo \esc_html( $name_label ); ?></label>
							<?php endif; ?>
							<input id="<?php echo \esc_attr( $input_id . '-name' ); ?>" type="text" name="name" placeholder="<?php echo \esc_attr( $name_placeholder ); ?>" />
						</div>
						<?php if ( $display_last_name ) : ?>
							<div class="newspack-newsletters-name-input-item">
								<?php if ( $display_input_label ) : ?>
									<label for="<?php echo \esc_attr( $input_id . '-last-name' ); ?>"><?php echo \esc_html( $last_name_label ); ?></label>
								<?php endif; ?>
								<input id="<?php echo \esc_attr( $input_id . '-last-name' ); ?>" type="text" name="last_name" placeholder="<?php echo \esc_attr( $last_name_placeholder ); ?>" />
							</div>
						<?php endif; ?>
					</div>
				<?php endif; ?>
				<?php do_action( 'newspack_newsletters_subscribe_block_before_email_field', $attrs ); ?>
				<div class="newspack-newsletters-email-input">
					<?php if ( $email_label ) : ?>
						<label for="<?php echo \esc_attr( $input_id . '-email' ); ?>"><?php echo \esc_html( $email_label ); ?></label>
					<?php endif; ?>
					<input
						id="<?php echo \esc_attr( $input_id . '-email' ); ?>"
						type="email"
						name="npe"
						autocomplete="email"
						placeholder="<?php echo \esc_attr( $attrs['placeholder'] ); ?>"
						<?php // Brackets are encoded so the later content filters keep the address as plain text. ?>
						value="<?php echo \esc_attr( str_replace( [ '[', ']' ], [ '&#91;', '&#93;' ], (string) $email ) ); ?>"
						<?php if ( $is_email_error ) : ?>
							aria-invalid="true"
							aria-describedby="<?php echo \esc_attr( $input_id . '-email-message' ); ?>"
						<?php endif; ?>
					/>
					<?php render_honeypot_field( $attrs['placeholder'] ); ?>
					<?php if ( $provider && 'mailchimp' === $provider->service && $attrs['mailchimpDoubleOptIn'] ) : ?>
						<input type="hidden" name="double_optin" value="1" />
					<?php endif; ?>

					<button
						class="<?php echo \esc_attr( get_block_button_classes( $attrs ) ); ?>"
						type="submit"
						style="<?php echo \esc_attr( get_block_button_styles( $attrs ) ); ?>"
						<?php if ( $use_count ) : ?>
							data-labels="<?php echo \esc_attr( \wp_json_encode( get_labels_by_count( fn( $count ) => get_button_label( $attrs, $count ), count( $selectable_ids ) ) ) ); ?>"
						<?php endif; ?>
					>
						<span class="submit"><?php echo \esc_html( $button_label ); ?></span>
					</button>
				</div>
			</form>
		<?php endif; ?>
		<div class="newspack-newsletters-subscribe__response">
			<div class="newspack-newsletters-subscribe__icon"></div>
			<div class="newspack-newsletters-subscribe__message">
				<?php if ( ! empty( $message ) || $subscribed ) : ?>
					<?php if ( $subscribed ) : ?>
						<p><?php echo \wp_kses_post( $attrs['successMessage'] ); ?></p>
					<?php else : ?>
						<p id="<?php echo \esc_attr( $input_id . '-email-message' ); ?>" class="message status-400" role="alert"><?php echo \wp_kses_post( $message ); ?></p>
					<?php endif; ?>
				<?php endif; ?>
			</div>
		</div>
	</div>
	<?php
	return ob_get_clean();
}

/**
 * Utility to assemble the class for a server-side rendered block.
 *
 * @param array $attrs Block attributes.
 *
 * @return string Class list separated by spaces.
 */
function get_block_classes( $attrs = [] ) {
	$classes = [];
	if ( isset( $attrs['align'] ) && ! empty( $attrs['align'] ) ) {
		$classes[] = 'align' . $attrs['align'];
	}
	if ( isset( $attrs['className'] ) ) {
		array_push( $classes, $attrs['className'] );
	}
	if ( 1 < count( $attrs['lists'] ) ) {
		$classes[] = 'multiple-lists';
	}
	// The lists sit before the email field unless the block asks otherwise.
	if ( 'after' === ( $attrs['listsPosition'] ?? 'before' ) ) {
		$classes[] = 'has-lists-after';
	}
	if ( get_list_columns( $attrs ) ) {
		$classes[] = 'has-list-columns';
	}
	return implode( ' ', $classes );
}

/**
 * Check if button text is set to the default color.
 *
 * @param array $attrs Block attributes.
 *
 * @return bool Whether text color is default.
 */
function is_button_text_default( $attrs = [] ) {
	if ( '#ffffff' === $attrs['textColor'] ) {
		return true;
	}
	return false;
}

/**
 * Check if button background is set to the default color.
 *
 * @param array $attrs Block attributes.
 *
 * @return bool Whether background color is default.
 */
function is_button_background_default( $attrs = [] ) {
	if ( '#dd3333' === $attrs['backgroundColor'] ) {
		return true;
	}
	return false;
}

/**
 * Utility to assemble the class for a server-side rendered block button.
 *
 * @param array $attrs Block attributes.
 *
 * @return string Class list separated by spaces.
 */
function get_block_button_classes( $attrs = [] ) {
	$classes   = [];
	$classes[] = 'submit-button';
	if ( wp_is_block_theme() ) {
		$classes[] = 'wp-element-button';
	}

	if ( ! is_button_text_default( $attrs ) ) {
		$classes[] = 'has-text-color';
	}

	if ( ! is_button_background_default( $attrs ) ) {
		$classes[] = 'has-background-color';
	}

	if ( '' !== $attrs['backgroundColorName'] ) {
		$classes[] = 'has-' . $attrs['backgroundColorName'] . '-background-color';
	}

	if ( '' !== $attrs['textColorName'] ) {
		$classes[] = 'has-' . $attrs['textColorName'] . '-color';
	}

	return implode( ' ', $classes );
}

/**
 * Utility to assemble the styles for a server-side rendered block button.
 *
 * @param array $attrs Block attributes.
 *
 * @return string Class list separated by spaces.
 */
function get_block_button_styles( $attrs = [] ) {
	$style = '';

	if ( ! is_button_text_default( $attrs ) ) {
		$text_color = get_button_color( $attrs['textColor'], $attrs['textColorName'] );
		if ( $text_color ) {
			$style .= 'color: ' . $text_color . ';';
		}
	}

	if ( ! is_button_background_default( $attrs ) ) {
		$background_color = get_button_color( $attrs['backgroundColor'], $attrs['backgroundColorName'] );
		if ( $background_color ) {
			$style .= 'background-color: ' . $background_color . ';';
			$style .= '--newspack-newsletters-subscribe-button-bg: ' . $background_color . ';';
		}
	}
	return $style;
}

/**
 * The CSS value of a button color attribute.
 *
 * On a block theme a palette color is written as its preset variable, so it
 * follows the palette, as the theme's dark mode does, instead of keeping the
 * value it had when it was picked. The saved hex stays as the fallback for a
 * slug that has since left the palette.
 *
 * @param mixed  $color The color value.
 * @param string $name  The palette slug, or an empty string for a custom color.
 * @return string The color, or an empty string if it is not a plain CSS color.
 */
function get_button_color( $color, $name ) {
	if ( wp_is_block_theme() && is_string( $name ) && preg_match( '/^[a-z0-9-]+$/', $name ) ) {
		$fallback = is_string( $color ) ? sanitize_hex_color( trim( $color ) ) : '';
		return $fallback ? 'var(--wp--preset--color--' . $name . ', ' . $fallback . ')' : 'var(--wp--preset--color--' . $name . ')';
	}
	return sanitize_button_color( $color );
}

/**
 * Validate a button color attribute before it is written into an inline style.
 *
 * The color picker stores the color value itself (a palette color's value or a
 * custom one), which can be a hex code, a color function or a CSS variable.
 *
 * @param mixed $color Color attribute value.
 * @return string The color, or an empty string if it is not a plain CSS color.
 */
function sanitize_button_color( $color ) {
	if ( ! is_string( $color ) ) {
		return '';
	}
	$color = trim( $color );
	$pattern = '/^(#[0-9a-f]{3,8}|(rgba?|hsla?)\([0-9a-z.,%\s\/+-]+\)|var\(--[a-z0-9_-]+\)|[a-z]+)$/i';
	return preg_match( $pattern, $color ) ? $color : '';
}

/**
 * The reader-facing message for an error code from the form handler.
 *
 * The no-JS redirect carries only the code, so the page looks the message up
 * here rather than printing text from the URL.
 *
 * @param string $code Error code.
 * @return string
 */
function get_error_message( $code ) {
	switch ( $code ) {
		case 'invalid_email':
			return __( 'You must enter a valid email address.', 'newspack-newsletters' );
		case 'no_lists':
			return __( 'You must select a list.', 'newspack-newsletters' );
		default:
			$provider = \Newspack_Newsletters::get_service_provider();
			$message  = $provider ? $provider->get_reader_error_message() : '';
			return $message ? $message : __( 'Sorry, an error has occurred. Please try again later or contact us for support.', 'newspack-newsletters' );
	}
}

/**
 * Send the form response to the client, whether it's a JSON or GET request.
 *
 * @param mixed $data The response to send to the client.
 */
function send_form_response( $data ) {
	$is_error = \is_wp_error( $data );
	if ( \wp_is_json_request() ) {
		if ( $is_error ) {
			// Only the message and the code: the WP_Error's data can carry the
			// provider's raw response. The code is already public in the no-JS redirect.
			$message = $data->get_error_message();
			$code    = $data->get_error_code();
			\wp_send_json( compact( 'message', 'code' ), 400 );
			exit;
		} else {
			$data['newspack_newsletters_subscribed'] = 1;
			$data                                    = array_intersect_key( $data, array_flip( RESPONSE_KEYS ) );
			// array_key_exists() rather than isset(): isset() is false for null, so a
			// `metadata` of null would skip this branch and ship as `"metadata": null`
			// -- the exact shape the normalization below exists to prevent.
			if ( array_key_exists( 'metadata', $data ) ) {
				// `metadata` is itself an allowlisted key, so a non-array value under it
				// would otherwise skip this nested filter and reach the caller as-is.
				// Normalizing to an empty array keeps the shape stable for view.js, which
				// reads `metadata` on every response, rather than passing through
				// whatever shape happened to arrive.
				$data['metadata'] = is_array( $data['metadata'] ) ? array_intersect_key( $data['metadata'], array_flip( METADATA_KEYS ) ) : [];
			}
			\wp_send_json( $data, 200 );
			exit;
		}
	} elseif ( isset( $_SERVER['REQUEST_METHOD'] ) && 'GET' === $_SERVER['REQUEST_METHOD'] ) {
		$args_to_remove = [
			'_wp_http_referer',
			FORM_ACTION,
		];

		$args = [ 'newspack_newsletters_subscribed' => $is_error ? '0' : '1' ];

		if ( $is_error ) {
			$args['message'] = $data->get_error_code();
		} else {
			$args_to_remove = array_merge( $args_to_remove, [ 'email', 'lists' ] );
		}

		\wp_safe_redirect(
			\add_query_arg(
				$args,
				\remove_query_arg( $args_to_remove )
			)
		);
		exit;
	}
}

/**
 * Process newsletter signup form.
 */
function process_form() {
	if ( ! isset( $_REQUEST[ FORM_ACTION ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return;
	}

	// Honeypot trap.
	if ( ! empty( $_REQUEST['email'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return send_form_response( [ 'email' => \sanitize_email( $_REQUEST['email'] ) ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	// reCAPTCHA test.
	$current_page_url = \wp_parse_url( \wp_get_raw_referer() );
	if ( ! empty( $current_page_url['path'] ) ) {
		$current_page_url = \esc_url( \home_url( $current_page_url['path'] ) );
	}
	if ( method_exists( 'Newspack\Recaptcha', 'can_use_captcha' ) && apply_filters( 'newspack_recaptcha_verify_captcha', \Newspack\Recaptcha::can_use_captcha(), $current_page_url, 'newletter_subscription_form_block' ) ) {
		$captcha_result = \Newspack\Recaptcha::verify_captcha();
		if ( \is_wp_error( $captcha_result ) ) {
			return send_form_response( $captcha_result );
		}
	}

	// The "true" email address field is called `npe` due to the honeypot strategy.
	// The browser accepts addresses WordPress does not, such as one without a dot
	// in the domain, so the sanitized address is what must be valid.
	$email = isset( $_REQUEST['npe'] ) && is_string( $_REQUEST['npe'] ) ? \sanitize_email( \wp_unslash( $_REQUEST['npe'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( ! \is_email( $email ) ) {
		return send_form_response( new \WP_Error( 'invalid_email', get_error_message( 'invalid_email' ) ) );
	}

	if ( ! isset( $_REQUEST['lists'] ) || ! is_array( $_REQUEST['lists'] ) || empty( $_REQUEST['lists'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return send_form_response( new \WP_Error( 'no_lists', get_error_message( 'no_lists' ) ) );
	}

	$last_name = isset( $_REQUEST['last_name'] ) ? \sanitize_text_field( $_REQUEST['last_name'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$name      = trim(
		sprintf(
			'%s %s',
			isset( $_REQUEST['name'] ) ? \sanitize_text_field( $_REQUEST['name'] ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$last_name
		)
	);
	$lists     = array_map( 'sanitize_text_field', $_REQUEST['lists'] ); // phpcs:ignore
	$popup_id  = isset( $_REQUEST['newspack_popup_id'] ) ? (int) $_REQUEST['newspack_popup_id'] : false; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$gate_post_id = isset( $_REQUEST['gate_post_id'] ) ? (int) $_REQUEST['gate_post_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- See METADATA_KEYS.
	$current_page_url = \wp_get_raw_referer();
	if ( strpos( $current_page_url, 'http' ) !== 0 ) {
		$current_page_url = \home_url( $current_page_url );
	}
	$metadata = [
		'current_page_url'                => $current_page_url,
		'newspack_popup_id'               => $popup_id,
		'newsletters_subscription_method' => 'newsletters-subscription-block',
	];
	if ( $gate_post_id > 0 ) {
		$metadata['gate_post_id'] = $gate_post_id;
	}

	// Handle Mailchimp double opt-in option.
	$provider = \Newspack_Newsletters::get_service_provider();
	if ( $provider && 'mailchimp' === $provider->service && isset( $_REQUEST['double_optin'] ) && '1' === $_REQUEST['double_optin'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$metadata['status'] = 'pending';
	}

	$registered_user      = false;
	$verification_payload = [];
	// Default to "did not authenticate" so the response-side registration gate below is safe
	// even when Reader Activation is disabled/unavailable (the branch that assigns it is skipped).
	$authenticate = false;
	if ( \class_exists( '\Newspack\Reader_Activation' ) && \Newspack\Reader_Activation::is_enabled() ) {
		$metadata = array_merge( $metadata, [ 'registration_method' => 'newsletters-subscription' ] );
		if ( $popup_id ) {
			$metadata['registration_method'] = 'newsletters-subscription-popup';
		}
		// Authenticate the new reader only when the browser has no existing session. A
		// logged-in browser (a returning reader, or a shared device still carrying a prior
		// reader's cookie) must still get an account created for the submitted email — but
		// without re-authenticating as that email. Skipping registration entirely when logged
		// in is what silently orphaned these signups: the email landed in the ESP list with
		// no WordPress account. See NPPM-2936.
		$authenticate    = ! \is_user_logged_in();
		$registered_user = \Newspack\Reader_Activation::register_reader( $email, $name, $authenticate, $metadata );
		// register_reader() can return false (existing user) or a WP_Error; only proceed when
		// we got a positive integer user ID for a freshly-created reader.
		// Only signal a registration to the current browser when this signup authenticated
		// the new reader (a clean, logged-out visitor). When a reader is already logged in we
		// create the account for the submitted email without authenticating it, so the current
		// session must not be told "you just registered" — otherwise the other reader's
		// registration (its `registered` flag, verification prompt, and `reader_registered`
		// activity) would be recorded against this browser's reader. See NPPM-2936.
		if ( $authenticate && is_int( $registered_user ) && $registered_user > 0 ) {
			$metadata['registered'] = '1';

			// Surface verification state so the frontend can trigger the post-registration
			// verification flow. Guarded with method_exists so we degrade gracefully when
			// running against an older newspack-plugin that doesn't expose the helper yet.
			if ( method_exists( '\Newspack\Reader_Activation', 'get_verification_payload' ) ) {
				$verification_payload = \Newspack\Reader_Activation::get_verification_payload( (int) $registered_user );
			}
		}
	}

	$contact = [
		'name'     => $name ?? null,
		'email'    => $email,
		'metadata' => $metadata,
	];

	// The write path leaves out lists this address may not join. When none would
	// remain, make no subscribe call and send the usual success response.
	$provider_name = $provider ? $provider->service : '';
	$has_open_list = ! empty( \apply_filters( 'newspack_newsletters_contact_lists', $lists, $contact, $provider_name ) );
	if ( $has_open_list ) {
		$result = \Newspack_Newsletters_Contacts::subscribe(
			$contact,
			$lists,
			true, // Async.
			'User subscribed via Newsletters Subscription block'
		);
	} else {
		$result = new \WP_Error( 'newspack_newsletters_no_open_lists', 'None of the requested lists is open to this address.' );
	}

	/**
	 * Fires after subscribing a user to a list.
	 *
	 * @param string              $email  Email address of the reader.
	 * @param bool|array|WP_Error $result Contact data if it was added, True if it async subscription strategy was used or error otherwise.
	 * @param array               $metadata Some metadata about the subscription. Always contains `current_page_url`, `newspack_popup_id` and `newsletters_subscription_method` keys.
	 */
	\do_action( 'newspack_newsletters_subscribe_form_processed', $email, $result, $metadata );

	if ( ! $has_open_list ) {
		$result = true;
	}

	// The async subscription strategy returns true.
	if ( true === $result ) {
		$result = [];
	}

	if ( \is_wp_error( $result ) ) {
		// Get a reader-friendly error message to show to the user.
		$provider = \Newspack_Newsletters::get_service_provider();
		if ( $provider ) {
			$reader_error = $provider->get_reader_error_message(
				[
					'email' => $email,
					'lists' => $lists,
				],
				$result
			);
			$result = new \WP_Error( $result->get_error_code(), $reader_error );
		}
		return send_form_response( $result );
	}

	// Propagate the form action for subsequent form submissions.
	$result[ FORM_ACTION ] = '1';

	// Append additional metadata to the result.
	$result['metadata'] = $metadata;

	// Surface registration + verification state so the frontend can trigger the
	// post-registration verification flow when a brand-new reader account was created and
	// authenticated in this browser. `get_verification_payload()` always returns both
	// `verified` and `verification_nonce` keys (with empty/null sentinels when not
	// applicable); the frontend gates on the `verification_nonce` being a non-empty string.
	// Skipped when a reader is already logged in: the new account belongs to a different
	// email, not this session, so registration must not be surfaced to the current reader.
	if ( $authenticate && is_int( $registered_user ) && $registered_user > 0 ) {
		$result['email']      = $email;
		$result['registered'] = 1;
		$result               = array_merge( $result, $verification_payload );
	}

	return send_form_response( $result );
}
add_action( 'template_redirect', __NAMESPACE__ . '\\process_form' );
