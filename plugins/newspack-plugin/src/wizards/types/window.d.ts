declare global {
	/**
	 * What the Readers screen's export modal needs, localized as
	 * window.newspackSubscribers.export. The two option maps and printProducts
	 * come from CSV_Exports::get_modal_options(), the same source as the PHP
	 * export modal.
	 */
	interface NewspackReadersExportConfig {
		ajaxUrl: string;
		action: string;
		stopAction: string;
		nonce: string;
		maxCustomDateFormatLength: number;
		// Delimiter key (what the form posts) => translated label.
		delimiters: Record< string, string >;
		// PHP date format => "sample (format)" label.
		dateFormats: Record< string, string >;
		// Whether any product is print, and the shipping products nobody marked,
		// for the notice the modal shows while none is.
		printProducts: NewspackPrintProducts;
	}

	/**
	 * CSV_Exports::get_modal_options()'s printProducts. `unmarked` comes from
	 * Print_Products::get_unmarked_shipping_products(): up to ten products, and
	 * how many there are in all. It's empty once any product is print.
	 */
	interface NewspackPrintProducts {
		hasAny: boolean;
		unmarked: {
			items: Array< { id: number; name: string; editUrl: string } >;
			total: number;
		};
	}

	interface Window {
		newspackWizardsAdminHeader: {
			tabs: Array<{
				textContent: string;
				href: string;
				forceSelected: boolean;
			}>;
			breadcrumbs: Array<{ label: string; url?: string }>;
		};
		newspackAudience: {
			has_reader_activation: boolean;
			has_memberships: boolean;
			new_subscription_lists_url: string;
			reader_activation_url: string;
			// Setup screen (views/setup).
			can_use_salesforce?: boolean;
			// Salesforce OAuth redirect URL, used by the Salesforce settings component.
			salesforce_redirect_url?: string;
			available_newsletter_lists?:
				| import( '../../../packages/components/src/sortable-newsletter-list-control' ).NewsletterList[]
				| { errors: Record< string, string > };
			my_account_links_menus?: Array< { value: string; label: string } >;
			// Settings > Discussion "Show Avatars", which Reader Profile Photos needs.
			show_avatars?: boolean;
			// Reader Profile Photos is offered on block themes only.
			can_use_reader_avatars?: boolean;
			// Reader Revenue runs on WooCommerce.
			is_platform_wc?: boolean;
			// Why gift subscriptions can't be turned on, or empty when they can.
			gift_unavailable_reason?: string;
			gift_description_default?: string;
			// Coupons a publisher can offer gift recipients as their gift ends.
			gift_offer_coupons?: Array< { value: string; label: string } >;
			// Invoices, statements and the cancel-donation message: Newspack platform with My Account v1.
			can_use_billing_documents?: boolean;
			preview_query_keys: {
				[K in PromptOptionsBaseKey]: string;
			};
			preview_post: string;
			preview_archive: string;
			// Optional: only localized when the content-gifting and institutions
			// features are available, so every read guards with `?.`.
			available_products?: PurchasableProductOption[];
			content_gifting?: {
				can_use_gifting?: {
					errors?: Record< string, string[] >;
				};
			};
			institutional_access_url?: string;
			// The Readers list's admin URL.
			readers_url?: string;
			// Downloads the monthly pageviews of each institution as a CSV.
			institution_usage_url?: string;
			content_banner?: {
				supports_theme_style: boolean;
				uses_site_theme: boolean;
				theme_button_bg: string;
				theme_button_ink: string;
				theme_font_heading: string;
				theme_font_body: string;
				site_bg: string;
				site_text: string;
				site_button_bg: string;
				site_button_ink: string;
			};
			// Optional: consumers guard with `?.`/fallbacks because the
			// payload can be absent (plugin filter strips it, non-Audience
			// mount, HMR reseed) — keep the type honest about that.
			emails?: {
				dependencies: Record< string, boolean >;
				postType: string;
				initial?: {
					newspack_emails: Record< string, unknown >[];
					post_type: string;
				};
				isNewspackPlatform: boolean;
			};
		};
		newspackAudienceCampaigns: {
			api: string;
			preview_post: string;
			preview_archive: string;
			frontend_url: string;
			custom_placements: {
				[key: string]: string;
			};
			overlay_placements: string[];
			overlay_sizes: Array<{
				value: string;
				label: string;
				block_theme_only?: boolean;
			}>;
			is_block_theme?: boolean;
			preview_query_keys: {
				[K in PromptOptionsBaseKey]: string;
			};
			experimental: boolean;
			// Feature flags: present only when the campaign manager localizes them.
			contextual_prompts_enabled?: boolean;
			ab_testing_enabled?: boolean;
			criteria: CampaignsCriteriaConfig[];
		};
		newspackAudienceDonations: {
			can_use_name_your_price: boolean;
		};
		newspackAudienceSubscriptions: {
			tabs: Array<{
				slug: string;
				label: string;
				path: string;
			}>;
			memberships_url: string;
			memberships_active: boolean;
			primary_product: string;
			eligible_products: Array<{
				id: string;
				title: string;
			}>;
			upgrade_subscription_url: string;
			audience_management_enabled?: string;
			audience_management_url?: string;
		};
		newspackAudienceIntegrations: {
			esp_provider?: string;
		};
		newspackAudienceContentGates: {
			api: string;
			available_access_rules: AccessRules;
			available_content_rules: ContentRules;
			// Rules stored on gates that the editor doesn't offer. `unavailable` marks a
			// slug that no longer resolves to a registered taxonomy.
			extra_content_rules?: Record< string, ContentRule & { unavailable?: boolean } >;
			// Archive pages a gate can be shown on, keyed by archive rule slug.
			available_archive_rules?: Record< string, ContentRule >;
			edit_gate_layout_url: string;
			// wp_localize_script() stringifies booleans ('1'/''); the wizard writes real booleans back.
			presave_checks_enabled: boolean | string;
			default_gate_status: GateStatus;
			feed_restriction_modes?: { value: FeedRestrictionMode; label: string }[];
			// True while WooCommerce Memberships governs feeds, which makes the feed
			// controls inert until cutover. Same wp_localize_script() stringification
			// as presave_checks_enabled above ('1'/''), so read it truthily.
			feeds_governed_by_memberships?: boolean | string;
			// Why the feed control has no effect, when an integration decides what feeds
			// show. Empty when the publisher may choose.
			feed_restriction_lock_reason?: string;
			// '1' while WooCommerce Memberships is active, which shows the warning on
			// every screen that edits gates. Only ever the wp_localize_script() string;
			// nothing writes a boolean back.
			memberships_active?: string;
			institutional_access_default_text?: string;
			comment_restriction_default_message?: string;
			// Audience Management is a prerequisite for content gates. Only ever the
			// string wp_localize_script() produced ('1' on, '' off) - nothing writes a
			// real boolean back, so typing it wider would invite a `=== true` that can
			// never hold. Read it via hasAudienceManagement() in audience/components/audience-management-required.
			//
			// Optional because both keys are absent on a page whose localized config
			// predates this feature, which the readers already handle: hasAudienceManagement()
			// fails closed through `?.`, and the prerequisite screen falls back to ''.
			audience_management_enabled?: string;
			audience_management_url?: string;
		};
		// Localized by Subscribers_Wizard::enqueue_scripts_and_styles(). Absent
		// unless the Subscribers wizard page is being rendered, and the tests set
		// it partially, so every field is optional and the readers guard with
		// `||`/`?.`.
		newspackSubscribers?: {
			// The publisher's group-label overrides, blank when unset.
			groupLabel?: string;
			groupLabelPlural?: string;
			// The translated default nouns, used when no override is set.
			groupLabelDefault?: string;
			groupLabelDefaultPlural?: string;
			// Sentence templates that wrap the group noun, translated server-side.
			groupPhrases?: Record< string, string >;
			showAvatars?: boolean;
			// The /avatars endpoint's batch cap, so the client batches to it.
			avatarBatchCap?: number;
			// Whether the site has plans, and donations through WooCommerce, to show.
			hasPlans?: boolean;
			tracksDonations?: boolean;
			// The site's newsletter lists, for the Newsletters filter. Empty without the Newsletters plugin.
			newsletterLists?: Array< { id: string; title: string } >;
			// The institutions that count readers, for the Institution filter and column. Empty when the site has none.
			institutions?: Array< { id: number; title: string } >;
			// The Institutions list's admin URL.
			institutionsUrl?: string;
			// Whether the current user may export readers. The settings below
			// are sent only when they may.
			canExport?: boolean;
			export?: NewspackReadersExportConfig;
		};
		newspack_aux_data?: {
			has_completed_setup?: boolean | string;
			is_e2e?: boolean;
		};
	}

	// Setup/Complete screens read the localized Audience payload as a bare global
	// (`/* global newspackAudience */`), the same object as `window.newspackAudience`.
	const newspackAudience: Window[ 'newspackAudience' ];
}

export { };
