/**
 * Internal dependencies
 */
import type { LogoImages, LogoSlot } from '../../site-logos';

export type SiteLogoAttributes = {
	logo: LogoSlot;
	inDarkMode: 'switch' | 'keep';
	width?: number;
	isLink: boolean;
	linkTarget: string;
	// Read from the saved markup, which WordPress prints when the plugin is off.
	fallbackUrl?: string;
	fallbackAlt?: string;
	fallbackHref?: string;
};

/**
 * Data from Site_Logo_Block::get_editor_data().
 */
export type SiteLogoEditorData = {
	is_available: boolean;
	replaces_core: boolean;
	is_email: boolean;
	has_dark_mode: boolean;
	home_url: string;
	site_name: string;
	heading_font: string;
	logos: LogoImages;
};
