/**
 * Reading and writing the light and dark palettes in a site's global styles.
 */

export type PaletteColor = { slug: string; name: string; color: string };

type Origins = { theme?: PaletteColor[]; custom?: PaletteColor[] };

export type GlobalSettings = {
	color?: { palette?: PaletteColor[] | Origins; [ key: string ]: unknown };
	custom?: { newspackDarkPalette?: Record< string, string >; [ key: string ]: unknown };
	[ key: string ]: unknown;
};

const getOrigins = ( settings?: GlobalSettings ): Origins => {
	const palette = settings?.color?.palette;
	return ( Array.isArray( palette ) ? { theme: palette } : palette ) ?? {};
};

/**
 * The theme's palette with the site's edits.
 */
export const getThemeColors = ( user?: GlobalSettings, base?: GlobalSettings ): PaletteColor[] =>
	getOrigins( user ).theme ?? getOrigins( base ).theme ?? [];

/**
 * Every light color the site uses, by slug. A custom color replaces a theme
 * one with the same slug.
 */
export const getLightPalette = ( user?: GlobalSettings, base?: GlobalSettings ): Record< string, string > =>
	Object.fromEntries(
		[ ...getThemeColors( user, base ), ...( getOrigins( user ).custom ?? getOrigins( base ).custom ?? [] ) ].map( ( { slug, color } ) => [
			slug,
			color,
		] )
	);

/**
 * The dark colors the site has changed.
 */
export const getOverrides = ( user?: GlobalSettings ): Record< string, string > => user?.custom?.newspackDarkPalette ?? {};

/**
 * Settings with a new set of changed dark colors. Leaves nothing behind when
 * there are none, so a reset compares equal to a site that never changed any.
 */
export const withOverrides = ( user: GlobalSettings | undefined, overrides: Record< string, string > ): GlobalSettings => {
	const { custom, ...settings } = user ?? {};
	const { newspackDarkPalette, ...rest } = custom ?? {}; // eslint-disable-line @typescript-eslint/no-unused-vars
	const nextCustom = Object.keys( overrides ).length ? { ...rest, newspackDarkPalette: overrides } : rest;
	return Object.keys( nextCustom ).length ? { ...settings, custom: nextCustom } : settings;
};

/**
 * The list an edit was made from: the one with the fewest differences. Lists
 * go from newest to oldest. Core waits before it hands over an edit, and the
 * server can answer with a new dark palette in the meantime.
 */
export const findEditedList = ( lists: PaletteColor[][], edited: PaletteColor[] ): PaletteColor[] => {
	const countChanges = ( list: PaletteColor[] ) =>
		edited.filter( ( { slug, color } ) => color !== list.find( item => item.slug === slug )?.color ).length;
	return lists.reduce( ( closest, list ) => ( countChanges( list ) < countChanges( closest ) ? list : closest ), lists[ 0 ] ?? [] );
};

/**
 * Add the colors that differ from the ones on screen to the changed ones. The
 * color picker can return an alpha channel, which a palette on a solid page
 * has no use for.
 */
export const collectOverrides = ( overrides: Record< string, string >, shown: PaletteColor[], edited: PaletteColor[] ): Record< string, string > => {
	const next = { ...overrides };
	edited.forEach( ( { slug, color } ) => {
		const solid = /^#[0-9a-f]{8}$/i.test( color ) ? color.slice( 0, 7 ) : color;
		if ( solid !== shown.find( item => item.slug === slug )?.color ) {
			next[ slug ] = solid;
		}
	} );
	return next;
};
