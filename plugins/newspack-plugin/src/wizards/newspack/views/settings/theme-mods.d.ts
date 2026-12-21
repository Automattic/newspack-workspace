/**
 * Theme names without `newspack` prefix.
 */
type ThemeNames = 'theme' | 'scott' | 'nelson' | 'katharine' | 'sacha' | 'joseph';

/**
 * Theme names with `newspack` prefix.
 */
type NewspackThemes = `newspack-${ ThemeNames }`;

/**
 * Property on theme mods endpoint.
 */
interface Etc {
	post_count: string;
}

/**
 * Theme and brand schema.
 */
interface ThemeData< T = {} > {
	etc: Etc;
	theme: '' | NewspackThemes;
	theme_mods: ThemeMods< T >;
	homepage_patterns: HomepagePattern[];
	// Null on a classic theme.
	block_theme?: BlockThemeStyles | null;
	// The palettes as edited on screen. Not part of the server's response.
	palette?: BlockThemePalette;
}

/**
 * One color of a block theme's palette.
 */
interface BlockThemeColor {
	slug: string;
	name: string;
	color: string;
	// The theme's own color, before the site changed it. Empty for a color the theme doesn't have.
	default?: string;
}

/**
 * The light colors of a block theme, and the dark colors picked by hand, keyed by slug.
 */
interface BlockThemePalette {
	light: Record< string, string >;
	dark: Record< string, string >;
}

/**
 * The active block theme's colors and fonts. `dark` is null when the theme has no second palette to show.
 */
interface BlockThemeStyles {
	has_dark_mode: boolean;
	light: BlockThemeColor[];
	dark: BlockThemeColor[] | null;
	dark_picks?: Record< string, string >;
	fonts: string[];
}

/**
 * Homepage pattern schema.
 */
type HomepagePattern = {
	content: string;
	image: string;
};

/**
 * A logo theme mod: an empty string when unset, an attachment object once a
 * logo is selected (via ImageUpload) or loaded from the server, or null when
 * the upload is cleared.
 */
type ThemeModLogo = string | { id?: number; url?: string; width?: number; height?: number; [ key: string ]: unknown } | null;

/**
 * Theme and Brand.
 */
interface ThemeAndBrand {
	// Colors.
	header_color: string; // Possible values from context
	theme_colors: string;
	primary_color_hex: string;
	secondary_color_hex: string;

	// Typography.
	font_body: string;
	font_header: string;
	font_body_stack?: string;
	font_header_stack?: string;
	accent_allcaps: boolean;
	custom_font_import_code?: string;
	custom_font_import_code_alternate?: string;

	// Header.
	header_center_logo: boolean;
	header_simplified: boolean;
	header_solid_background: boolean;
	header_color_hex: string;
	custom_logo: ThemeModLogo;
	logo_size: number;
	header_text: boolean;
	header_display_tagline: boolean;

	// Footer.
	footer_copyright: string;
	footer_color: string;
	footer_color_hex: string;
	newspack_footer_logo: ThemeModLogo;
	footer_logo_size: string;

	// Homepage pattern.
	homepage_pattern_index: number;

	// Dark mode (present when the theme has one).
	newspack_dark_mode?: boolean;

	// A block theme's other logos.
	newspack_logo_reversed?: ThemeModLogo;
	newspack_logo_alt?: ThemeModLogo;
	newspack_logo_alt_reversed?: ThemeModLogo;
}

/**
 * Theme mods component.
 */
type ThemeModComponentProps< T = ThemeMods > = {
	update: ( a: Partial< T > ) => void;
	isFetching?: boolean;
	data: T;
};

/**
 * Recirculation schema.
 */
interface Recirculation {
	relatedPostsEnabled: boolean;
	relatedPostsError: WizardApiErrorType | null;
	relatedPostsMaxAge: number;
	relatedPostsUpdated: boolean;
}

/**
 * Primary Category settings.
 */
interface PrimaryCategoryData {
	enabled: boolean;
	yoast_active: boolean;
}

/**
 * Advanced settings.
 */
interface AdvancedSettings {
	// Author Bio.
	show_author_bio: boolean;
	show_author_email: boolean;
	author_bio_length: number;

	// Default Featured Image and Post/Page Template.
	featured_image_default: string;
	post_template_default: string;
	page_template_default: string;

	// Featured Image and Post Template for All Posts.
	featured_image_all_posts: string;
	post_template_all_posts: string;

	// Media Credits.
	newspack_image_credits_placeholder_url?: string;
	newspack_image_credits_class_name: string;
	newspack_image_credits_prefix_label: string;
	newspack_image_credits_placeholder: number | null;
	newspack_image_credits_auto_populate: boolean;

	// Post Date.
	post_time_ago: boolean;
	post_time_ago_cut_off: number;
	post_updated_date: boolean;
	post_updated_date_threshold: number;

	// Web app display mode.
	pwa_display_mode: string;

	// Post content fallback image.
	post_content_fallback_image?: string | null;

	// Private Tags settings (present unless the feature is opted out via the NEWSPACK_PRIVATE_TAGS_DISABLED constant or the newspack_private_tags_enabled filter).
	// Individual keys are optional because updates are deep-merged, so a single-key payload is a valid update.
	newspack_private_tags_settings?: {
		all?: boolean;
		archives?: boolean;
		feeds?: boolean;
		feed_terms?: boolean;
		tag_links?: boolean;
		tag_clouds?: boolean;
		css_classes?: boolean;
		gam_targeting?: boolean;
		yoast_metadata?: boolean;
		yoast_sitemap?: boolean;
		reader_data?: boolean;
		[ key: string ]: boolean | undefined;
	};
}

interface MiscSettings {
	/**
	 * Misc.
	 */
	custom_css_post_id: number;
}

interface ThemeMods extends ThemeAndBrand, AdvancedSettings, MiscSettings {}
