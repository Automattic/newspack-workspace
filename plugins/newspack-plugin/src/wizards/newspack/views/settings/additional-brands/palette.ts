/**
 * A brand's light and dark colors on a block theme, worked out from what the brand saved.
 */

export type ThemeColor = { theme_mod_name?: string; label: string; default?: string };

export type PaletteColor = {
	slug: string;
	name: string;
	// What the brand has until it picks its own.
	start: string;
	color: string;
	// The main site's.
	main: string;
};

export type Picks = Record< string, string >;

export const isSameColor = ( a = '', b = '' ) => a.toLowerCase() === b.toLowerCase();

/**
 * The light colors the brand picked itself.
 *
 * @param brand       Brand.
 * @param colorPrefix Prefix of palette colors in the brand's saved colors.
 */
export const getLightPicks = ( brand: Brand, colorPrefix: string ): Picks =>
	Object.fromEntries(
		( brand.meta._theme_colors || [] )
			.filter( ( { name } ) => name.startsWith( colorPrefix ) )
			.map( ( { name, color } ) => [ name.slice( colorPrefix.length ), color ] )
	);

/**
 * The brand's light palette: the main site's colors, then the style variation it starts from, then its own picks.
 *
 * @param brand            Brand.
 * @param themeColors      Colors registered for brands; on block themes, the main site's palette.
 * @param data             The block theme data of the settings page.
 * @param data.colorPrefix Prefix of palette colors in the brand's saved colors.
 * @param data.palettes    The style variations that have a palette.
 */
export const getLightColors = (
	brand: Brand,
	themeColors: ThemeColor[],
	{ colorPrefix, palettes }: Pick< BlockThemeData, 'colorPrefix' | 'palettes' >
): PaletteColor[] => {
	const picks = getLightPicks( brand, colorPrefix );
	const variation = palettes.find( ( { title } ) => title === brand.meta._block_theme_palette )?.colors || {};
	return themeColors
		.filter( color => color.theme_mod_name?.startsWith( colorPrefix ) )
		.map( ( { theme_mod_name: name = '', label, default: main = '' } ) => {
			const slug = name.slice( colorPrefix.length );
			const start = variation[ slug ] ?? main;
			return { slug, name: label || slug, start, color: picks[ slug ] ?? start, main };
		} );
};

/**
 * The dark colors that are not worked out from the brand's light ones: the main site's, for the colors the
 * brand left alone, and the base the brand picked, because the other colors are measured on it.
 *
 * @param colors   The brand's light palette.
 * @param mainDark The main site's dark palette.
 * @param picks    The dark colors the brand picked.
 */
export const getKnownDarkColors = ( colors: PaletteColor[], mainDark: Picks, picks: Picks ): Picks => ( {
	...Object.fromEntries(
		colors.filter( ( { slug, color, main } ) => mainDark[ slug ] && isSameColor( color, main ) ).map( ( { slug } ) => [ slug, mainDark[ slug ] ] )
	),
	...( picks.base && { base: picks.base } ),
} );

/**
 * Change one color, and keep only the colors that differ from where the brand started.
 *
 * @param picks The colors the brand picked.
 * @param slug  Color to change.
 * @param color New color; an empty value resets it.
 * @param start What the brand has without a pick of its own. Unknown when undefined.
 */
export const withPick = ( picks: Picks, slug: string, color: string, start?: string ): Picks => {
	const next = { ...picks, [ slug ]: color };
	if ( ! color || ( start !== undefined && isSameColor( color, start ) ) ) {
		delete next[ slug ];
	}
	return next;
};
