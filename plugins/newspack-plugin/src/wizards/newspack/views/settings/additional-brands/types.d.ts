interface ThemeColorsMeta {
	color: string;
	name: string;
	theme_mod_name?: string;
	default?: string;
}

/**
 * A brand's logo: an attachment ID as it is saved, and the image once it is loaded or picked.
 */
type BrandLogo = number | Attachment | { id: number; url: string; [ key: string ]: unknown } | null;

type BrandLogoKey = '_logo' | '_logo_reversed' | '_logo_alt' | '_logo_alt_reversed';

type Brand = {
	id: number;
	count: number;
	description: string;
	link: string;
	name: string;
	slug: string;
	taxonomy: string;
	parent: number;
	meta: {
		_custom_url: string;
		_show_page_on_front: number;
		_logo: BrandLogo;
		_logo_reversed?: BrandLogo;
		_logo_alt?: BrandLogo;
		_logo_alt_reversed?: BrandLogo;
		_dark_mode?: 'yes' | 'no';
		_theme_colors: ThemeColorsMeta[];
		_menus: Array< {
			location: string;
			menu: number;
		} >;
		_block_theme_menus: Record< string, number >;
		_block_theme_parts: Record< string, string >;
		_block_theme_palette: string;
		_block_theme_dark_palette?: Record< string, string >;
	};
};

type BlockThemeMenu = {
	value: number;
	label: string;
	editUrl: string;
};

type BlockThemePart = {
	slug: string;
	title: string;
	area: string;
	source: string;
	editUrl: string;
	navs: Array< { id: number; fallback: boolean } >;
	copyOf: string;
};

type BlockThemeSlot = {
	slot: string;
	label: string;
	area: 'header' | 'footer' | 'sidebar';
	main: string;
};

type BlockThemeData = {
	slots: BlockThemeSlot[];
	parts: Record< string, BlockThemePart >;
	menus: BlockThemeMenu[];
	palettes: Array< { title: string; colors: Record< string, string > } >;
	colorPrefix: string;
	// The main site's dark mode. Null when the theme has none, and missing in older versions of the brands plugin.
	darkMode?: { enabled: boolean; palette: Record< string, string > } | null;
	hasLogoSet?: boolean;
};

interface PublicPage {
	id: string;
	title: { rendered: string };
}
