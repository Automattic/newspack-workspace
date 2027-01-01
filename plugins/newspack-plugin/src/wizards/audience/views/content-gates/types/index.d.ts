declare module '@wordpress/block-editor';

// No top-level imports here: they would turn this declaration file into a
// module and strip every type below of its global scope. Use inline
// import() types instead.
type HeaderAction = {
	type: 'primary' | 'secondary' | 'tertiary' | 'more';
	label: string;
	id?: string;
	ariaLabel?: string;
	icon?: import('@wordpress/icons').Icon | string;
	mobileIcon?: import('@wordpress/icons').Icon | string;
	disabled?: boolean;
	destructive?: boolean;
	isBusy?: boolean;
	action?: () => void;
	onClick?: () => void;
	href?: string;
	separator?: boolean;
};

// An entry in a section's kebab menu, or the header's secondary action. A
// HeaderAction without the store-assigned `type`: either an `action` callback
// or an `href` carries the behaviour.
type SectionMenuItem = Omit< HeaderAction, 'type' >;

// Single source of truth for each composite value shape: one-time purchase lives
// with its control, range bounds with the verdicts that read them.
type OneTimePurchaseRuleValue = import( '../../../../../content-gate/components/one-time-purchase-rule-control' ).OneTimePurchaseValue;
type RangeRuleValue = import( '../../../../../content-gate/utils/access-rule-value' ).RangeValue;
type GateAccessRuleValue = string | string[] | boolean | OneTimePurchaseRuleValue | RangeRuleValue;
type AccessRule = {
	name: string;
	default: GateAccessRuleValue;
	description?: string;
	id?: string;
	is_boolean?: boolean;
	// Whether the value is `{ min, max }` bounds on a number, rendered as a min/max control.
	is_range?: boolean;
	options?: { value: string; label: string }[];
	has_options: boolean;
	// Whether the options are searched on the server instead of listed in `options`.
	has_remote_options?: boolean;
	empty_grants_access?: boolean;
	empty_denies_access?: boolean;
	requires_value?: boolean;
	// Reader-data keys the server writes itself; present only on the `reader_data` rule.
	trusted_keys?: string[];
	// Whether the rule's key is one the server doesn't manage, so it matches no reader.
	is_untrusted?: boolean;
	// Whether the rule can judge a signed-out visitor, and so can let one skip registration.
	supports_anonymous?: boolean;
	placeholder?: string;
	value: GateAccessRuleValue;
};

type PublishedAgeRuleValue = import( '../../../../../content-gate/utils/published-age' ).PublishedAgeValue;
type GateContentRuleValue = string[] | PublishedAgeRuleValue;
type ContentRule = {
	name: string;
	default: GateContentRuleValue;
	description?: string;
	endpoint?: string;
	include_only?: boolean;
	options?: { value: string; label: string }[];
	value: GateContentRuleValue;
};

type MeteringScope = 'site' | 'gate';

type Metering = {
	enabled: boolean;
	count: number;
	period: 'week' | 'month';
	// Optional: gates saved before the setting existed lack the key; reads treat absence as the site meter.
	scope?: MeteringScope;
};

/** Whose allowance and banner a setting belongs to: signed-out or signed-in readers. */
type MeterAudience = 'anonymous' | 'registered';

type SiteMeterConfig = {
	anonymous_count: number;
	registered_count: number;
	anonymous_period: 'week' | 'month';
	registered_period: 'week' | 'month';
};

type GateAccessRuleProps = {
	config: AccessRule;
	rule?: GateAccessRule;
	enabled?: boolean;
	onToggle?: (slug: string) => void;
	slug: string;
	exclusion?: boolean;
	onChange: (value: GateRuleValue) => void;
};

type GateContentRuleProps = {
	config: ContentRule;
	rule?: GateContentRule;
	enabled?: boolean;
	onToggle?: (slug: string) => void;
	slug: string;
	onChange: (value: GateContentRuleValue) => void;
	onChangeExclusion?: (value: boolean) => void;
	isNewsletter?: boolean;
	children?: React.ReactNode;
};

type GateRuleControlProps = {
	slug: string;
	value: GateRuleValue;
	exclusion?: boolean;
	onChange: (value: GateRuleValue) => void;
	onChangeExclusion?: (value: boolean) => void;
	isStatic?: boolean;
};

type AccessRules = {
	[key: string]: AccessRule;
};

type ContentRules = {
	[key: string]: ContentRule;
};

type GateAccessRule = {
	slug: string;
	value: GateAccessRuleValue;
};

type GateContentRule = {
	slug: string;
	value: GateContentRuleValue;
	exclusion?: boolean;
};

// Archive pages a gate stands in for. `value` holds post type slugs.
type GateArchiveRule = {
	slug: string;
	value: string[];
};

type GateStatus = 'publish' | 'draft' | 'pending' | 'future' | 'private' | 'trash';

// How a premium newsletter gate decides whether to add readers to its lists:
// follow the site-wide setting, or force it on or off for this gate.
type AutoSignupMode = 'default' | 'on' | 'off';

type Gate = {
	id: number;
	title: string;
	priority: number;
	status: GateStatus;
	isExpanded?: boolean;
	collapse?: boolean;
	content_rules: GateContentRule[];
	content_rules_match: 'all' | 'any';
	archive_rules?: GateArchiveRule[];
	registration: Registration;
	custom_access: CustomAccess;
	// Premium newsletter gates only. Absence means 'default' and false.
	auto_signup?: AutoSignupMode;
	hide_lists?: boolean;
	// Read-only facts the server adds for the priority warnings. Never saved.
	priority_hints?: GatePriorityHints;
};

type GatePriorityHints = {
	// Child term IDs by taxonomy, then by the ID of a term the gate's content rules name.
	term_descendants?: Record< string, Record< string, number[] > >;
	// Parent product ID by the ID of a product variation the gate's access rules name.
	product_parents?: Record< string, number >;
};

type Registration = {
	active: boolean;
	metering: Metering;
	require_verification: boolean;
	// Optional: the edit UI rebuilds this object without `gate_layout_id`
	// (see edit/registration.tsx), and the server falls back to the gate ID.
	gate_layout_id?: number;
	// Conditions that count a signed-out visitor as registered.
	access_rules: GateAccessRuleGroup[];
};

type GateAccessRuleGroup = GateAccessRule[];

type CustomAccess = {
	active: boolean;
	metering: Metering;
	// Optional: the edit UI rebuilds this object without `gate_layout_id`
	// (see edit/custom-access.tsx), and the server falls back to the gate ID.
	gate_layout_id?: number;
	access_rules: GateAccessRuleGroup[];
	// Optional: gates saved before the setting existed lack the key; reads treat absence as ON.
	payment_recovery_grace?: boolean;
};

// All fields are optional: the settings screens build these objects
// incrementally by spreading a possibly-empty stored config, and every read
// falls back to a default (e.g. `config?.content_gifting?.limit || 10`).
type ContentGiftingConfig = {
	enabled?: boolean;
	limit?: number;
	interval?: string;
	expiration_time?: number;
	expiration_time_unit?: string;
	style?: string;
	bg_color?: string;
	button_color?: string;
	text_color?: string;
	button_text_color?: string;
	shadow?: boolean | number;
	cta_label?: string;
	button_label?: string;
	cta_type?: string;
	cta_product_id?: number;
	cta_url?: string;
};

type MeteringCountdownConfig = {
	// The REST layer sanitizes this to an int, so reads must not assume a boolean
	// and writes should stay int-shaped to keep dirty checks honest.
	enabled?: boolean | number;
	style?: string;
	bg_color?: string;
	button_color?: string;
	text_color?: string;
	button_text_color?: string;
	shadow?: boolean | number;
	cta_label?: string;
	button_label?: string;
	cta_url?: string;
	cta_type?: string;
	cta_product_id?: number;
};

type FeedRestrictionMode = 'truncate' | 'exclude';

// An audience in the site's email provider. A whole list has no sublist, and a
// sublist that belongs to no one list has no list.
type NewsletterAudience = {
	provider: string;
	list_id: string;
	sublist_id: string;
	label: string;
};

type AdvancedSettingsConfig = {
	restrict_feeds: boolean;
	feed_restriction_mode: FeedRestrictionMode;
	newsletter_link_bypass_enabled: boolean;
	newsletter_link_paid_audiences: NewsletterAudience[];
	institutional_access_text: string;
	// 0 leaves commenting to the site's Discussion Settings.
	comment_restriction_gate_id: number;
	comment_restriction_message: string;
	comment_restriction_purchase_url: string;
	comment_require_full_name: boolean;
};

type GateSettings = {
	site_meter?: SiteMeterConfig;
	content_gifting?: ContentGiftingConfig;
	countdown_banner?: Record< MeterAudience, MeteringCountdownConfig >;
	advanced_settings?: AdvancedSettingsConfig;
	has_institutions?: boolean;
	// Capability flags the gates endpoint returns alongside the stored settings.
	has_newsletters?: boolean;
	// The Premium Newsletters wizard's site-wide auto-signup setting.
	auto_signup?: boolean;
};

type GateConfig = {
	gates: Gate[];
	config: GateSettings;
};

/**
 * Shape of the content-gates wizard store data (`useWizardData`): `gates` and
 * `config` are written under those keys via `updateWizardSettings`, alongside
 * the per-path request cache the store also maintains.
 */
type ContentGatesWizardData = {
	gates?: Gate[];
	config?: GateSettings;
};

// A product the publisher can attach to a gate CTA. Localized by the Audience
// wizard on `window.newspackAudience` (see wizards/types/window.d.ts).
type PurchasableProductOption = {
	label: string;
	value: number;
};

type Institution = {
	id: number;
	title: { raw: string; rendered: string };
	excerpt: { raw: string; rendered: string };
	featured_media: number;
	slug: string;
	status: string;
	meta: {
		np_institution_email_domain: string;
		np_institution_ip_range: string;
		np_institution_reader_data: string;
	};
	// The readers the institution covers through its email domain and reader data
	// rules. Null without such a rule; `count` is null until the first count is in.
	readers?: { count: number | null; counted_at: number | null; is_refreshing: boolean } | null;
	// The pageviews the institution's IP ranges opened in the last 30 days.
	// Null without IP ranges, unless earlier counts are still kept.
	ip_usage?: { pageviews: number; updated_at: number; started_at: number } | null;
};
