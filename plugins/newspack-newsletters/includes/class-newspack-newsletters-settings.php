<?php
/**
 * Newspack Newsletters Settings Page
 *
 * @package Newspack
 */

defined( 'ABSPATH' ) || exit;

use Newspack\Newsletters\Email_Renderers\Editor_Bootstrap;
use Newspack\Newsletters\Email_Renderers\Feature_Flag;
use Newspack\Newsletters\Subscription_Lists;

/**
 * Manages Settings page.
 */
class Newspack_Newsletters_Settings {
	/**
	 * Set up hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', [ __CLASS__, 'add_plugin_page' ] );
		add_action( 'admin_init', [ __CLASS__, 'page_init' ] );
		add_action( 'admin_head', [ __CLASS__, 'admin_head' ] );
		add_action( 'admin_footer', [ __CLASS__, 'admin_footer' ] );
		add_action( 'admin_init', [ __CLASS__, 'process_subscription_lists_update' ] );
		add_action( 'update_option_newspack_newsletters_public_posts_slug', [ __CLASS__, 'update_option_newspack_newsletters_public_posts_slug' ], 10, 2 );
	}

	/**
	 * Get newsletters settings url. Mirrors `Admin_Shell::is_bundled_mode()`
	 * — falls back to `class_exists` if Admin_Shell isn't loaded yet.
	 *
	 * @return string URL to settings page.
	 */
	public static function get_settings_url() {
		$is_bundled = class_exists( '\Newspack\Newsletters\Admin\Admin_Shell' )
			? \Newspack\Newsletters\Admin\Admin_Shell::is_bundled_mode()
			: class_exists( '\Newspack\Newspack' );
		$page_slug  = $is_bundled
			? 'newspack-newsletters-settings-admin'
			: 'newspack-newsletters-settings';
		$url        = admin_url( 'edit.php?post_type=newspack_nl_cpt&page=' . $page_slug );

		/**
		 * Filters the URL to the Newspack Newsletters settings page.
		 *
		 * @param string $url URL to the Newspack Newsletters settings page.
		 */
		return apply_filters( 'newspack_newsletters_settings_url', $url );
	}

	/**
	 * Retrieves list of settings.
	 *
	 * @return array Settings list.
	 */
	public static function get_settings_list() {

		$esp_list = [
			[
				'name'  => esc_html__( 'Select service provider', 'newspack-newsletters' ),
				'value' => '',
			],
		];

		foreach ( Newspack_Newsletters::get_registered_providers() as $provider_slug => $provider ) {
			$esp_list[] = [
				'name'  => $provider['name'],
				'value' => $provider_slug,
			];
		}

		$esp_list[] = [
			'name'  => esc_html__( 'Manual / Other', 'newspack-newsletters' ),
			'value' => 'manual',
		];

		$settings_list = array(
			array(
				'description' => esc_html__( 'Service Provider', 'newspack-newsletters' ),
				'key'         => 'newspack_newsletters_service_provider',
				'options'     => $esp_list,
				'type'        => 'select',
				'onboarding'  => true,
			),
			array(
				'description'       => esc_html__( 'Mailchimp API Key', 'newspack-newsletters' ),
				'key'               => 'newspack_mailchimp_api_key',
				'sanitize_callback' => [ __CLASS__, 'sanitize_credential' ],
				'type'              => 'text',
				'default'           => get_option( 'newspack_mailchimp_api_key', get_option( 'newspack_newsletters_mailchimp_api_key' ) ),
				'provider'          => 'mailchimp',
				'placeholder'       => esc_attr( '123457103961b1f4dc0b2b2fd59c137b-us1' ),
				'help'              => esc_html__( 'Find or generate your API key', 'newspack-newsletters' ),
				'helpURL'           => esc_url( 'https://mailchimp.com/help/about-api-keys/#Find_or_generate_your_API_key' ),
				'onboarding'        => true,
			),
			array(
				'description'       => esc_html__( 'Append recommended Mailchimp footer to layouts', 'newspack-newsletters' ),
				'key'               => 'newspack_mailchimp_auto_append_footer',
				'type'              => 'checkbox',
				'default'           => false,
				'provider'          => 'mailchimp',
				'sanitize_callback' => 'boolval',
				'onboarding'        => true,
			),
			array(
				'description'       => esc_html__( 'Resubscribe error message', 'newspack-newsletters' ),
				'key'               => 'newspack_newsletters_mailchimp_resubscribe_message',
				'type'              => 'textarea',
				'default'           => '',
				'provider'          => 'mailchimp',
				// Previews the real fallback copy, so it reads from the same getter the
				// fallback itself uses. Plain (unescaped) — the value is delivered over REST
				// and set as a React attribute (placeholder={ props.placeholder }); React
				// escapes attributes at render, so PHP-side esc_attr/esc_html here would only
				// encode the apostrophe (We&#039;ll).
				'placeholder'       => Newspack_Newsletters_Mailchimp::get_default_resubscribe_message(),
				'sanitize_callback' => 'wp_kses_post',
				'help'              => esc_html__( 'Shown to readers who unsubscribed from Mailchimp and try to resubscribe on the site. HTML links are allowed. Leave empty for the default message.', 'newspack-newsletters' ),
				'onboarding'        => false,
			),
			array(
				'description'       => esc_html__( 'Constant Contact API Key', 'newspack-newsletters' ),
				'key'               => 'newspack_newsletters_constant_contact_api_key',
				'sanitize_callback' => [ __CLASS__, 'sanitize_credential' ],
				'type'              => 'text',
				'provider'          => 'constant_contact',
				'onboarding'        => true,
			),
			array(
				'description'       => esc_html__( 'Constant Contact API Secret', 'newspack-newsletters' ),
				'key'               => 'newspack_newsletters_constant_contact_api_secret',
				'sanitize_callback' => [ __CLASS__, 'sanitize_credential' ],
				'type'              => 'text',
				'provider'          => 'constant_contact',
				'onboarding'        => true,
			),
			array(
				'description'       => esc_html__( 'ActiveCampaign API URL', 'newspack-newsletters' ),
				'key'               => 'newspack_newsletters_active_campaign_url',
				'sanitize_callback' => [ __CLASS__, 'sanitize_credential' ],
				'type'              => 'text',
				'provider'          => 'active_campaign',
				'onboarding'        => true,
			),
			array(
				'description'       => esc_html__( 'ActiveCampaign API Key', 'newspack-newsletters' ),
				'key'               => 'newspack_newsletters_active_campaign_key',
				'sanitize_callback' => [ __CLASS__, 'sanitize_credential' ],
				'type'              => 'text',
				'provider'          => 'active_campaign',
				'onboarding'        => true,
			),
			array(
				'description'       => esc_html__( 'ActiveCampaign campaign archive', 'newspack-newsletters' ),
				'key'               => Newspack_Newsletters_Active_Campaign::ARCHIVE_VISIBILITY_OPTION,
				'type'              => 'select',
				'options'           => [
					[
						'name'  => esc_html__( 'Same as newsletter visibility', 'newspack-newsletters' ),
						'value' => Newspack_Newsletters_Active_Campaign::ARCHIVE_VISIBILITY_INHERIT,
					],
					[
						'name'  => esc_html__( 'Always public', 'newspack-newsletters' ),
						'value' => Newspack_Newsletters_Active_Campaign::ARCHIVE_VISIBILITY_PUBLIC,
					],
					[
						'name'  => esc_html__( 'Always private', 'newspack-newsletters' ),
						'value' => Newspack_Newsletters_Active_Campaign::ARCHIVE_VISIBILITY_PRIVATE,
					],
				],
				'default'           => Newspack_Newsletters_Active_Campaign::ARCHIVE_VISIBILITY_INHERIT,
				'provider'          => 'active_campaign',
				'help'              => esc_html__( 'Public campaigns appear in the ActiveCampaign campaign archive. “Same as newsletter visibility” makes “Email and web” newsletters public and “Email only” newsletters private. Each newsletter can override this before it is sent; ActiveCampaign does not allow changing it afterwards. Changing this also affects drafts and scheduled newsletters that have no choice of their own.', 'newspack-newsletters' ),
				'sanitize_callback' => [ 'Newspack_Newsletters_Active_Campaign', 'sanitize_archive_visibility' ],
				'onboarding'        => false,
			),
			array(
				'default'           => 'newsletter',
				'description'       => esc_html__( 'Public Newsletter Posts Slug', 'newspack-newsletters' ),
				'key'               => 'newspack_newsletters_public_posts_slug',
				'sanitize_callback' => 'sanitize_title',
				'type'              => 'text',
				'onboarding'        => false,
			),

			/**
			 * Letterhead Creator key
			 *
			 * This key is required for folks who want to integrate promotions served through
			 * Letterhead into their newsletters. It's generally passed as a bearer token against LH
			 * API.
			 *
			 * @see https://help.tryletterhead.com/promotions-api-reference
			 */
			array(
				'default'           => '',
				'description'       => esc_html__( 'Letterhead API Key', 'newspack-newsletters' ),
				'key'               => Newspack_Newsletters_Letterhead::LETTERHEAD_WP_OPTION_KEY,
				'sanitize_callback' => [ __CLASS__, 'sanitize_credential' ],
				'type'              => 'text',
				'help'              => esc_html__( 'Promotions API reference', 'newspack-newsletters' ),
				'helpURL'           => esc_url( 'https://help.tryletterhead.com/promotions-api-reference' ),
				'onboarding'        => false,
			),

			/**
			 * Post Comments support.
			 */
			array(
				'default'           => false,
				'description'       => esc_html__( 'Allow comments to be enabled for public Newsletters', 'newspack-newsletters' ),
				'key'               => 'newspack_newsletters_support_comments',
				'sanitize_callback' => 'boolval',
				'type'              => 'checkbox',
				'onboarding'        => false,
			),

			array(
				'default'           => 'list',
				'description'       => esc_html__( 'Layout', 'newspack-newsletters' ),
				'key'               => Newspack_Newsletters_Subscription::MY_ACCOUNT_LAYOUT_OPTION,
				'sanitize_callback' => [ 'Newspack_Newsletters_Subscription', 'sanitize_my_account_layout' ],
				'type'              => 'toggle',
				'options'           => [
					[
						'name'  => _x( 'List', 'Newsletters page layout', 'newspack-newsletters' ),
						'value' => 'list',
					],
					[
						'name'  => _x( 'Grid', 'Newsletters page layout', 'newspack-newsletters' ),
						'value' => 'grid',
					],
				],
				'help'              => __( "Grid shows each newsletter's image above its name. It works best when every newsletter has an image.", 'newspack-newsletters' ),
				'group'             => 'my_account',
				'onboarding'        => false,
			),
			array(
				'default'           => '',
				'description'       => esc_html__( 'Newsletters Page Title', 'newspack-newsletters' ),
				'key'               => Newspack_Newsletters_Subscription::MY_ACCOUNT_TITLE_OPTION,
				'sanitize_callback' => 'sanitize_text_field',
				'type'              => 'text',
				'group'             => 'my_account',
				'onboarding'        => false,
			),
			array(
				'default'           => '',
				'description'       => esc_html__( 'Newsletters Page Description', 'newspack-newsletters' ),
				'key'               => Newspack_Newsletters_Subscription::MY_ACCOUNT_INTRO_OPTION,
				'sanitize_callback' => 'sanitize_textarea_field',
				'type'              => 'textarea',
				'group'             => 'my_account',
				'onboarding'        => false,
			),
			array(
				'default'           => '',
				'description'       => esc_html__( 'Message for Non-Subscribers', 'newspack-newsletters' ),
				'key'               => Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_MESSAGE_OPTION,
				'sanitize_callback' => 'sanitize_textarea_field',
				'type'              => 'textarea',
				'group'             => 'my_account',
				'placeholder'       => Newspack_Newsletters_Subscription::get_premium_cta_default_message(),
				'help'              => __( "Shown once on the page to readers who can't sign up for subscriber-only newsletters.", 'newspack-newsletters' ),
				'onboarding'        => false,
			),
			array(
				'default'           => '',
				'description'       => esc_html__( 'Subscribe Link Label', 'newspack-newsletters' ),
				'key'               => Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_LINK_LABEL_OPTION,
				'sanitize_callback' => 'sanitize_text_field',
				'type'              => 'text',
				'group'             => 'my_account',
				'placeholder'       => Newspack_Newsletters_Subscription::get_premium_cta_default_label(),
				'onboarding'        => false,
			),
			array(
				'default'           => 'product',
				'description'       => esc_html__( 'Subscribe Link Action', 'newspack-newsletters' ),
				'key'               => Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_TYPE_OPTION,
				'sanitize_callback' => [ 'Newspack_Newsletters_Subscription', 'sanitize_premium_cta_type' ],
				'type'              => 'toggle',
				'options'           => [
					[
						'name'  => __( 'Product', 'newspack-newsletters' ),
						'value' => 'product',
					],
					[
						'name'  => __( 'Landing page', 'newspack-newsletters' ),
						'value' => 'url',
					],
				],
				'help'              => __( 'Whether the subscribe link starts a product checkout or goes to a landing page.', 'newspack-newsletters' ),
				'group'             => 'my_account',
				'onboarding'        => false,
			),
			array(
				'default'           => '0',
				'description'       => esc_html__( 'Subscribe Link Product', 'newspack-newsletters' ),
				'key'               => Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_PRODUCT_OPTION,
				'sanitize_callback' => 'absint',
				'type'              => 'select',
				'options'           => [],
				'show_if'           => [ Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_TYPE_OPTION => 'product' ],
				'group'             => 'my_account',
				'onboarding'        => false,
			),
			array(
				'default'           => '',
				'description'       => esc_html__( 'Subscribe Link URL', 'newspack-newsletters' ),
				'key'               => Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_URL_OPTION,
				'sanitize_callback' => [ 'Newspack_Newsletters_Subscription', 'sanitize_premium_cta_url' ],
				'type'              => 'text',
				'help'              => __( 'Landing page the subscribe link goes to.', 'newspack-newsletters' ),
				'show_if'           => [ Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_TYPE_OPTION => 'url' ],
				'group'             => 'my_account',
				'onboarding'        => false,
			),
		);

		// The legacy renderer always uses the theme template, so there is nothing to choose.
		if ( Feature_Flag::is_enabled() ) {
			$settings_list[] = array(
				'default'           => Editor_Bootstrap::PUBLIC_TEMPLATE_THEME,
				'description'       => esc_html__( 'Public newsletter template', 'newspack-newsletters' ),
				'key'               => Editor_Bootstrap::PUBLIC_TEMPLATE_OPTION,
				'sanitize_callback' => [ Editor_Bootstrap::class, 'sanitize_public_template' ],
				'type'              => 'select',
				'options'           => [
					[
						'name'  => esc_html__( 'Theme template', 'newspack-newsletters' ),
						'value' => Editor_Bootstrap::PUBLIC_TEMPLATE_THEME,
					],
					[
						'name'  => esc_html__( 'Minimal', 'newspack-newsletters' ),
						'value' => Editor_Bootstrap::PUBLIC_TEMPLATE_MINIMAL,
					],
				],
				'help'              => __( "Theme template shows newsletters on your site with its header, navigation and footer. Minimal shows only the email: metered paywalls won't limit reading, analytics won't load, and sign-in windows only load with a paywall. This doesn't change the emails you send.", 'newspack-newsletters' ),
				'onboarding'        => false,
			);
		}

		if ( class_exists( 'Jetpack' ) && \Jetpack::is_module_active( 'related-posts' ) ) {
			$settings_list[] = array(
				'description' => esc_html__( 'Disable Related Posts on public newsletter posts?', 'newspack-newsletters' ),
				'key'         => 'newspack_newsletters_disable_related_posts',
				'type'        => 'checkbox',
				'onboarding'  => false,
			);
		}

		/**
		 * Filters the settings list.
		 *
		 * @param array $settings_list The settings list.
		 */
		$settings_list = apply_filters( 'newspack_newsletters_settings_list', $settings_list );

		// Filter out options related to unsupported providers.
		$supported_providers = Newspack_Newsletters::get_supported_providers();
		$settings_list       = array_reduce(
			$settings_list,
			function ( $acc, $item ) use ( $supported_providers ) {
				if ( ! empty( $item['provider'] ) && ! in_array( $item['provider'], $supported_providers, true ) ) {
					return $acc;
				}
				if ( 'newspack_newsletters_service_provider' === $item['key'] && ! empty( $item['options'] ) ) {
					$item['options'] = array_values(
						array_filter(
							$item['options'],
							function ( $option ) use ( $supported_providers ) {
								return ! $option['value'] || in_array( $option['value'], $supported_providers, true );
							}
						)
					);
				}
				$default       = ! empty( $item['default'] ) ? $item['default'] : false;
				$item['value'] = get_option( $item['key'], $default );
				$acc[]         = $item;
				return $acc;
			},
			[]
		);

		return $settings_list;
	}

	/**
	 * The settings list, with the choices that need a query filled in. Use it
	 * only where the fields are shown: get_settings_list() runs on every admin
	 * request.
	 *
	 * @return array[]
	 */
	public static function get_settings_list_with_options(): array {
		return array_map( [ __CLASS__, 'with_field_options' ], self::get_settings_list() );
	}

	/**
	 * Fill in the choices of a field that builds them on demand.
	 *
	 * @param array $setting Field from get_settings_list().
	 *
	 * @return array
	 */
	public static function with_field_options( array $setting ): array {
		if ( Newspack_Newsletters_Subscription::MY_ACCOUNT_PREMIUM_CTA_PRODUCT_OPTION !== ( $setting['key'] ?? '' ) ) {
			return $setting;
		}
		$setting['options'] = Newspack_Newsletters_Subscription::get_premium_cta_product_options();
		$setting['value']   = (string) absint( $setting['value'] ?? 0 );
		$product_id         = absint( $setting['value'] );
		if ( $product_id && 'product' === get_post_type( $product_id ) && ! in_array( $setting['value'], wp_list_pluck( $setting['options'], 'value' ), true ) ) {
			$status               = get_post_status_object( (string) get_post_status( $product_id ) );
			$name                 = self::get_product_name( $product_id );
			$setting['options'][] = [
				/* translators: 1: product name, 2: product status, such as Draft. */
				'name'  => $status && 'publish' !== $status->name ? sprintf( __( '%1$s (%2$s)', 'newspack-newsletters' ), $name, $status->label ) : $name,
				'value' => $setting['value'],
			];
		}
		if ( ! $product_id ) {
			$product_id = Newspack_Newsletters_Subscription::get_premium_cta_default_product();
		}
		if ( $product_id && 'product' === get_post_type( $product_id ) && 'publish' !== get_post_status( $product_id ) ) {
			/* translators: %s: product name. */
			$setting['help'] = sprintf( __( "%s isn't published, so readers don't see the link.", 'newspack-newsletters' ), self::get_product_name( $product_id ) );
		} elseif ( count( $setting['options'] ) < 2 ) {
			$setting['help'] = __( 'The link needs WooCommerce and a subscription product. Until then, use a landing page.', 'newspack-newsletters' );
		}
		return $setting;
	}

	/**
	 * A product's name as plain text, for the settings screens.
	 *
	 * @param int $product_id Product ID.
	 *
	 * @return string
	 */
	private static function get_product_name( int $product_id ): string {
		return html_entity_decode( (string) get_post_field( 'post_title', $product_id, 'raw' ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Register the classic Settings page.
	 *
	 * URL and screen-base stay stable; the visible menu link is removed
	 * so the React admin shell owns the entry.
	 */
	public static function add_plugin_page() {
		$parent_slug = 'edit.php?post_type=' . Newspack_Newsletters::NEWSPACK_NEWSLETTERS_CPT;
		add_submenu_page(
			$parent_slug,
			esc_html__( 'Newsletters Settings', 'newspack-newsletters' ),
			esc_html__( 'Settings', 'newspack-newsletters' ),
			'manage_options',
			'newspack-newsletters-settings-admin',
			[ __CLASS__, 'create_admin_page' ]
		);
		remove_submenu_page( $parent_slug, 'newspack-newsletters-settings-admin' );
	}

	/**
	 * Options page callback
	 */
	public static function create_admin_page() {
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Newsletters Settings', 'newspack-newsletters' ); ?></h1>
			<?php if ( Newspack_Newsletters::should_deprecate_campaign_monitor() ) : ?>
			<div class="newspack-newsletters-oauth notice notice-warning">
				<h2><?php esc_html_e( 'Campaign Monitor support will be deprecated', 'newspack-newsletters' ); ?></h2>
				<p><?php esc_html_e( 'Please connect a different service provider to ensure continued support.', 'newspack-newsletters' ); ?></p>
			</div>
			<?php endif; ?>
			<form method="post" action="options.php">
				<?php
				self::render_oauth_authorization();
				settings_fields( 'newspack_newsletters_options_group' );
				do_settings_sections( 'newspack-newsletters-settings-admin' );
				self::render_lists_table();
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Render OAuth authorization.
	 */
	private static function render_oauth_authorization() {
		$provider = Newspack_Newsletters::get_service_provider();
		if ( empty( $provider ) || ! method_exists( $provider, 'verify_token' ) ) {
			return;
		}
		$token = $provider->verify_token( true );
		if ( true === $token['valid'] || ! $token['auth_url'] ) {
			return;
		}
		?>
		<div class="newspack-newsletters-oauth notice notice-warning">
			<h2><?php esc_html_e( 'Authorize the application', 'newspack-newsletters' ); ?></h2>
			<p>
			<?php
			printf(
				/* translators: %s: email service provider name */
				esc_html__( 'Authorize %s to connect to Newspack.', 'newspack-newsletters' ),
				esc_html( $provider->name )
			);
			?>
				</p>
			<p><a href="<?php echo esc_url( $token['auth_url'] ); ?>" class="button"><?php esc_html_e( 'Authorize', 'newspack-newsletters' ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * Render table for subscription lists management.
	 */
	private static function render_lists_table() {
		$lists = Newspack_Newsletters_Subscription::get_lists();
		if ( is_wp_error( $lists ) || empty( $lists ) ) {
			?>
			<div class="notice notice-error">
				<p><?php echo esc_html( is_wp_error( $lists ) ? $lists->get_error_message() : __( 'No list data found.', 'newspack-newsletters' ) ); ?></p>
			</div>
			<?php
			return;
		}
		?>
		<div class="newspack-newsletters-subscription-lists">
			<h2><?php esc_html_e( 'Subscription Lists', 'newspack-newsletters' ); ?></h2>
			<?php if ( Subscription_Lists::get_add_new_url() ) : ?>
				<a class="primary button" id="newspack-newsletters-create" href="<?php echo esc_url( Subscription_Lists::get_add_new_url() ); ?>"><?php esc_html_e( 'Add new', 'newspack-newsletters' ); ?></a>
			<?php endif; ?>
			<div class="notice notice-warning changed-provider">
				<p><?php esc_html_e( 'Save changes to display the selected provider lists.', 'newspack-newsletters' ); ?></p>
			</div>
			<p><?php esc_html_e( 'Manage the lists available for subscription.', 'newspack-newsletters' ); ?></p>
			<table class="newspack-newsletters-lists-table">
				<thead>
					<tr>
						<th colspan="2" class="name"><?php esc_html_e( 'List name', 'newspack-newsletters' ); ?></th>
						<th class="details"><?php esc_html_e( 'List details', 'newspack-newsletters' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $lists as $list_index => $list ) :
						if ( ! is_array( $list ) || ! isset( $list['name'] ) ) {
							continue;
						}
						$checkbox_id = sprintf( 'newspack_newsletters_lists_%s_active', $list['id'] );
						?>
						<tr>
							<td class="active">
								<input
									id="<?php echo esc_attr( $checkbox_id ); ?>"
									type="checkbox"
									name="lists[<?php echo esc_attr( $list['id'] ); ?>][active]"
									<?php
									if ( $list['active'] ) {
										echo 'checked';
									}
									?>
								/>
							</td>
							<td class="name">
								<label for="<?php echo esc_attr( $checkbox_id ); ?>"><?php echo esc_html( $list['remote_name'] ); ?></strong>
								<br/>
								<small>
									<?php echo esc_html( $list['type_label'] ); ?>
									<?php if ( $list['edit_link'] ) : ?>
										(<a href="<?php echo esc_url( $list['edit_link'] ); ?>"><?php esc_html_e( 'Edit', 'newspack-newsletters' ); ?></a>)
									<?php endif; ?>
								</small>
							</td>
							<td class="details">
								<?php if ( 'local' === $list['type'] ) : ?>
									<b><?php echo esc_html( $list['title'] ); ?></b>
									<p><?php echo esc_html( $list['description'] ); ?></p>
									<input type="hidden" name="lists[<?php echo esc_attr( $list['id'] ); ?>][title]" value="<?php echo esc_attr( $list['title'] ); ?>" />
									<input type="hidden" name="lists[<?php echo esc_attr( $list['id'] ); ?>][description]" value="<?php echo esc_attr( $list['description'] ); ?>" />
								<?php else : ?>
									<input type="text" placeholder="<?php esc_attr_e( 'List title', 'newspack-newsletters' ); ?>" name="lists[<?php echo esc_attr( $list['id'] ); ?>][title]" value="<?php echo esc_attr( $list['title'] ); ?>" />
									<textarea placeholder="<?php esc_attr_e( 'List description', 'newspack-newsletters' ); ?>" name="lists[<?php echo esc_attr( $list['id'] ); ?>][description]"><?php echo esc_textarea( $list['description'] ); ?></textarea>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Print settings page styles.
	 */
	public static function admin_head() {
		if ( ! isset( $_GET['page'] ) || 'newspack-newsletters-settings-admin' !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		?>
		<style>
			.newspack-newsletters-lists-table {
				width: 100%;
			}
			.newspack-newsletters-lists-table th,
			.newspack-newsletters-lists-table td {
				text-align: left;
				padding-bottom: 1em;
				vertical-align: top;
			}
			.newspack-newsletters-lists-table td input[type=text],
			.newspack-newsletters-lists-table td textarea {
				width: 100%;
				display: block;
				margin: 0 0 1rem;
			}
			.newspack-newsletters-lists-table td textarea {
				height: 80px;
			}
			.newspack-newsletters-lists-table .active {
				width: 1%;
			}
			.newspack-newsletters-lists-table .name {
				padding-right: 1rem;
			}
			.newspack-newsletters-lists-table .details {
				width: 85%;
			}
		</style>
		<?php
	}

	/**
	 * Print settings scripts.
	 */
	public static function admin_footer() {
		if ( ! isset( $_GET['page'] ) || 'newspack-newsletters-settings-admin' !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		?>
		<script type="text/javascript">
			( function($) {
				$( document ).ready( function() {
					$( '.newspack-newsletters-subscription-lists' ).each( function() {
						var $container = $( this );
						var $changedNotice = $container.find( '.changed-provider' );
						$changedNotice.hide();
						$( 'select#newspack_newsletters_service_provider' ).on( 'change', function() {
							$container.hide();
							$changedNotice.show();
						} );
						$container.find( 'tr' ).each( function() {
							var $row      = $( this );
							var $checkbox = $row.find( 'input[type="checkbox"]' );
							var $inputs   = $row.find( 'input[type="text"],textarea' );
							$inputs.attr( 'disabled', ! $checkbox.is( ':checked' ) );
							$checkbox.on( 'change', function() {
								$inputs.attr( 'disabled', ! $checkbox.is( ':checked' ) );
							} );
						} );
					} );
					$( '.newspack-newsletters-oauth' ).each( function() {
						var $container = $( this );
						var $button = $container.find( '.button' );
						var authWindow;
						var onAuthorize = function() {
							location.reload();
						};
						$button.on( 'click', function( ev ) {
							ev.preventDefault();
							authWindow = window.open( $button.attr( 'href' ), 'newspack_newsletters_oauth', 'width=500,height=600' );
							authWindow.opener = { verify: onAuthorize };
						} );
					} );
				} );
			} )( jQuery );
		</script>
		<?php
	}

	/**
	 * Process subscription lists update.
	 */
	public static function process_subscription_lists_update() {
		$action = 'newspack_newsletters_options_group';
		if ( ! isset( $_POST['option_page'] ) || $action !== $_POST['option_page'] ) {
			return;
		}
		if ( ! \check_admin_referer( "$action-options" ) ) {
			\wp_die( \esc_html__( 'Invalid request.', 'newspack-newsletters' ), '', 400 );
		}
		if ( ! isset( $_POST['lists'] ) ) {
			return;
		}
		if ( ! is_array( $_POST['lists'] ) ) {
			\wp_die( \esc_html__( 'Invalid request.', 'newspack-newsletters' ), '', 400 );
		}
		$lists = [];
		foreach ( $_POST['lists'] as $list_id => $list_data ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$lists[] = [
				'id'          => $list_id,
				'active'      => isset( $list_data['active'] ) ? (bool) $list_data['active'] : false,
				'title'       => isset( $list_data['title'] ) ? sanitize_text_field( $list_data['title'] ) : '',
				'description' => isset( $list_data['description'] ) ? sanitize_textarea_field( wp_unslash( $list_data['description'] ) ) : '',
			];
		}
		Newspack_Newsletters_Subscription::update_lists( $lists );
	}

	/**
	 * Register and add settings
	 */
	public static function page_init() {
		add_settings_section(
			'newspack_newsletters_options_group',
			null,
			null,
			'newspack-newsletters-settings-admin'
		);
		foreach ( self::get_settings_list() as $setting ) {
			$args = [
				'sanitize_callback' => ! empty( $setting['sanitize_callback'] ) ? $setting['sanitize_callback'] : 'sanitize_text_field',
			];
			register_setting(
				'newspack_newsletters_options_group',
				$setting['key'],
				$args
			);
			add_settings_field(
				$setting['key'],
				$setting['description'],
				[ __CLASS__, 'newspack_newsletters_settings_callback' ],
				'newspack-newsletters-settings-admin',
				'newspack_newsletters_options_group',
				$setting
			);
		}
	}

	/**
	 * Render settings fields.
	 *
	 * @param string $setting Setting key.
	 */
	public static function newspack_newsletters_settings_callback( $setting ) {
		$setting     = self::with_field_options( $setting );
		$key         = $setting['key'];
		$type        = $setting['type'];
		$description = $setting['description'];
		$value       = empty( $setting['value'] ) && ! empty( $setting['default'] ) ? $setting['default'] : $setting['value'];

		if ( 'select' === $type || 'toggle' === $type ) {
			$options     = $setting['options'];
			$add_options = '';

			foreach ( $options as $option ) {
				$add_options .= '<option ' . ( (string) $value === (string) $option['value'] ? 'selected' : '' ) . ' value="' . esc_attr( $option['value'] ) . '">' . esc_html( $option['name'] ) . '</option>';
			}

			$allowed_html = array(
				'option' => array(
					'value'    => array(),
					'selected' => array(),
				),
			);

			printf(
				'<select id="%s" name="%s" value="%s">%s</select>',
				esc_attr( $key ),
				esc_attr( $key ),
				esc_attr( $value ),
				wp_kses( $add_options, $allowed_html )
			);
		} elseif ( 'checkbox' === $type ) {
			?>
				<input
					type="checkbox"
					id="<?php echo esc_attr( $key ); ?>"
					name="<?php echo esc_attr( $key ); ?>"
					<?php if ( ! empty( $value ) ) : ?>
						checked
					<?php endif; ?>
				/>
			<?php
		} elseif ( 'textarea' === $type ) {
			printf(
				'<textarea id="%s" name="%s" rows="4" class="widefat">%s</textarea>',
				esc_attr( $key ),
				esc_attr( $key ),
				esc_textarea( $value )
			);
		} else {
			printf(
				'<input type="text" id="%s" name="%s" value="%s" class="widefat" />',
				esc_attr( $key ),
				esc_attr( $key ),
				esc_attr( $value )
			);
		}
	}

	/**
	 * Hook into public posts slug option after save, to flush permalinks.
	 *
	 * @param string $old_value The old value.
	 * @param string $new_value The new value.
	 */
	public static function update_option_newspack_newsletters_public_posts_slug( $old_value, $new_value ) {
		// Prevent empty slug value.
		if ( empty( $new_value ) ) {
			return update_option( 'newspack_newsletters_public_posts_slug', 'newsletter' ); // Return early to prevent flushing rewrite rules twice.
		}

		Newspack_Newsletters::register_cpt();
		flush_rewrite_rules(); // phpcs:ignore
	}

	/**
	 * Sanitize an ESP credential: trim it and nothing else. sanitize_text_field()
	 * strips percent-encoded octets such as `%2B`, which API keys and secrets can hold.
	 *
	 * @param mixed $value Submitted value.
	 *
	 * @return string
	 */
	public static function sanitize_credential( $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Sanitize a settings update the way the settings screen does: each setting
	 * through its own sanitize callback, or sanitize_text_field(). Keys that aren't
	 * settings are dropped.
	 *
	 * @param mixed $settings Values keyed by setting key.
	 *
	 * @return array
	 */
	public static function sanitize_settings( mixed $settings ): array {
		$sanitized = [];
		if ( ! is_array( $settings ) ) {
			return $sanitized;
		}
		foreach ( self::get_settings_list() as $setting ) {
			$key = isset( $setting['key'] ) ? $setting['key'] : '';
			if ( '' === $key || ! array_key_exists( $key, $settings ) ) {
				continue;
			}
			$callback          = ! empty( $setting['sanitize_callback'] ) && is_callable( $setting['sanitize_callback'] ) ? $setting['sanitize_callback'] : 'sanitize_text_field';
			$sanitized[ $key ] = call_user_func( $callback, is_scalar( $settings[ $key ] ) ? $settings[ $key ] : '' );
		}
		return $sanitized;
	}

	/**
	 * Update settings.
	 *
	 * @param array $settings Update.
	 */
	public static function update_settings( $settings ) {
		foreach ( $settings as $key => $value ) {
			update_option( $key, $value );
		}
	}
}

// Boot only when the main plugin file loaded this, not another plugin's autoloader.
if ( is_admin() && defined( 'NEWSPACK_NEWSLETTERS_PLUGIN_FILE' ) ) { // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Internal path constant, set by the main plugin file.
	Newspack_Newsletters_Settings::init();
}
