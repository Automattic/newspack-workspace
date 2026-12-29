/**
 * Rules for blocks that set their own colors. The front end applies the same
 * rules in includes/class-block-dark-colors.php.
 */

/**
 * Internal dependencies
 */
import { getConfig } from './config';

export type DarkColors = {
	text?: string;
	background?: string;
	gradient?: string;
	keepLight?: boolean;
};

export type DarkColorKey = 'text' | 'background' | 'gradient';

type Style = {
	color?: { text?: string; background?: string; gradient?: string; [ key: string ]: unknown };
	background?: { gradient?: string; backgroundClip?: string; backgroundImage?: unknown; [ key: string ]: unknown };
	elements?: { link?: { color?: { text?: string; [ key: string ]: unknown }; [ key: string ]: unknown }; [ key: string ]: unknown };
	[ key: string ]: unknown;
};

export type ColorAttributes = {
	className?: string;
	textColor?: string;
	backgroundColor?: string;
	gradient?: string;
	style?: Style;
	customBackgroundColor?: string;
	newspackDark?: DarkColors;
	[ key: string ]: unknown;
};

type PresetType = 'color' | 'gradient';

const DARK_KEYS: DarkColorKey[] = [ 'text', 'background', 'gradient' ];

/**
 * Cover is always pinned: its photo is the same on a dark page, so the overlay
 * and text on top of it have to be too.
 */
const ALWAYS_LIGHT_BLOCK = 'core/cover';

/**
 * Core's default palette. Posts can still use it when the theme does not offer
 * it, and it has no dark version. White is left out: it was also in the classic
 * theme's palette, which the stylesheet maps to this one.
 */
const FIXED_SLUGS = [
	'black',
	'cyan-bluish-gray',
	'pale-pink',
	'vivid-red',
	'luminous-vivid-orange',
	'luminous-vivid-amber',
	'light-green-cyan',
	'vivid-green-cyan',
	'pale-cyan-blue',
	'vivid-cyan-blue',
	'vivid-purple',
];

/**
 * Marks the theme's footers. A block with this class on a dark palette color
 * is a dark surface in both schemes.
 */
const FOOTER_CLASS = 'is-footer';

/**
 * Added next to the pinned class when a block is pinned because it is a dark
 * surface.
 */
const DARK_SURFACE_CLASS = 'newspack-dark-surface';

const toPreset = ( type: PresetType, slug: string ) => `var:preset|${ type }|${ slug }`;

/**
 * The preset slug in a stored value, from either form core writes.
 */
export const getPresetSlug = ( value: string | undefined, type: PresetType ): string | undefined =>
	typeof value === 'string'
		? value.match( new RegExp( `^(?:var:preset\\|${ type }\\||var\\(--wp--preset--${ type }--)([^)|]+)\\)?$` ) )?.[ 1 ]
		: undefined;

/**
 * The slug of the palette color a value shows, with or without a fallback for
 * other themes. When this site has no such color, the fallback is what shows,
 * so that is read instead.
 */
const getPaletteSlug = ( value?: string ): string | undefined => {
	const match = value?.trim().match( /^var\(\s*--wp--preset--color--([a-z0-9_-]+)\s*,(.+)\)$/i );
	if ( ! match ) {
		return getPresetSlug( value?.trim(), 'color' );
	}
	const [ , slug, fallback ] = match;
	// The theme prints accent-contrast outside the palette.
	if ( slug === 'accent-contrast' || slug in ( getConfig().lightPalette ?? {} ) ) {
		return slug;
	}
	// Core prints its default colors on every site, so their fallback never shows.
	return slug === 'white' || FIXED_SLUGS.includes( slug ) ? undefined : getPaletteSlug( fallback );
};

/**
 * Same as cleanEmptyObject() in the block editor, which does not export it.
 */
const cleanEmptyObject = < T >( object: T ): T | undefined => {
	if ( object === null || typeof object !== 'object' || Array.isArray( object ) ) {
		return object;
	}
	const entries = Object.entries( object )
		.map( ( [ key, value ] ) => [ key, cleanEmptyObject( value ) ] )
		.filter( ( [ , value ] ) => value !== undefined );
	return entries.length ? ( Object.fromEntries( entries ) as T ) : undefined;
};

const isTextGradient = ( style?: Style ) => style?.background?.backgroundClip === 'text';

/**
 * A block's light colors, whichever attributes they are stored in. A gradient
 * clipped to the text is a text color, so it is left out.
 */
export const getLightColors = ( { textColor, backgroundColor, gradient, style }: ColorAttributes ): Record< DarkColorKey, string | undefined > => ( {
	text: textColor ? toPreset( 'color', textColor ) : style?.color?.text || undefined,
	background: backgroundColor ? toPreset( 'color', backgroundColor ) : style?.color?.background || undefined,
	gradient: gradient
		? toPreset( 'gradient', gradient )
		: ( ! isTextGradient( style ) && style?.background?.gradient ) || style?.color?.gradient || undefined,
} );

/**
 * Whether a color is so see-through that the page behind it decides how it
 * looks. A custom property counts when it falls back to a see-through color,
 * since its own value is unknown here.
 */
const isSeeThrough = ( value: string ): boolean => {
	const color = value.trim().toLowerCase();
	const fallback = color.match( /^var\(\s*--[\w-]+\s*,(.+)\)$/ );
	if ( fallback ) {
		return isSeeThrough( fallback[ 1 ] );
	}
	if ( color === 'transparent' ) {
		return true;
	}
	const hex = color.match( /^#(?:[0-9a-f]{3}([0-9a-f])|[0-9a-f]{6}([0-9a-f]{2}))$/ );
	if ( hex ) {
		return ( hex[ 2 ] ? parseInt( hex[ 2 ], 16 ) / 255 : parseInt( hex[ 1 ], 16 ) / 15 ) < 0.5;
	}
	const alpha = color.match( /^(?:rgba|hsla)\([^,]+,[^,]+,[^,]+,\s*([\d.]+)(%?)\s*\)$|\/\s*([\d.]+)(%?)\s*\)$/ );
	return !! alpha && Number( alpha[ 1 ] ?? alpha[ 3 ] ) / ( ( alpha[ 2 ] ?? alpha[ 4 ] ) === '%' ? 100 : 1 ) < 0.5;
};

/**
 * Whether a color follows the palette into dark mode.
 */
const followsPalette = ( value?: string ) => {
	const slug = getPaletteSlug( value );
	// A site can have a color of its own under one of core's slugs.
	return !! slug && ( ! FIXED_SLUGS.includes( slug ) || slug in ( getConfig().lightPalette ?? {} ) );
};

/**
 * What a block's background does on a dark page: 'custom' stays the same,
 * 'palette' follows the palette.
 */
const getBackgroundKind = ( attributes: ColorAttributes ): 'custom' | 'palette' | null => {
	const { background = attributes.customBackgroundColor, gradient } = getLightColors( attributes );
	if ( gradient || attributes.style?.background?.backgroundImage ) {
		return 'custom';
	}
	if ( followsPalette( background ) ) {
		return 'palette';
	}
	return ! background || isSeeThrough( background ) ? null : 'custom';
};

/**
 * Change some dark colors. Returns undefined when nothing is left, which keeps
 * the attribute out of the saved block.
 */
export const updateDarkColors = ( current: DarkColors | undefined, changes: Partial< DarkColors > ): DarkColors | undefined => {
	const next = { ...current, ...changes };
	const entries = Object.entries( next ).filter( ( [ , value ] ) => !! value );
	return entries.length ? ( Object.fromEntries( entries ) as DarkColors ) : undefined;
};

/**
 * Whether a block needs the flag that pins it. Only a palette color does:
 * anything else has no dark version and pins on its own.
 */
const shouldKeepLight = ( attributes: ColorAttributes, dark: DarkColors | undefined ) => {
	const { background, gradient } = getLightColors( attributes );
	return ! dark?.background && ! dark?.gradient && ( followsPalette( background ) || !! getPresetSlug( gradient, 'gradient' ) );
};

/**
 * Attributes after the Light text color changes.
 *
 * @param attributes The block's attributes.
 * @param value      The new color, or undefined to clear it.
 */
export const setLightText = ( attributes: ColorAttributes, value?: string ): ColorAttributes => {
	const { style } = attributes;
	const slug = getPresetSlug( value, 'color' );
	const nextStyle: Style = { ...style, color: { ...style?.color, text: slug ? undefined : value } };
	// Core keeps a link color in step with the text color while the two match.
	const linkColor = style?.elements?.link?.color?.text;
	if ( linkColor !== undefined && linkColor === getLightColors( attributes ).text ) {
		nextStyle.elements = {
			...style?.elements,
			link: { ...style?.elements?.link, color: { ...style?.elements?.link?.color, text: value } },
		};
	}
	return { textColor: slug, style: cleanEmptyObject( nextStyle ) };
};

const withoutBackgroundClass = ( className?: string ) =>
	className
		?.split( ' ' )
		.filter( name => name !== 'has-background' )
		.join( ' ' ) || undefined;

/**
 * Attributes after the Light background or gradient changes, written to the
 * same places as core's own Background panel.
 *
 * @param attributes                 The block's attributes.
 * @param changes                    What changes.
 * @param changes.background         The new color. Undefined clears it.
 * @param changes.gradient           The new gradient. Undefined clears it.
 * @param supportsBackgroundGradient Whether the block stores gradients in `style.background`.
 */
export const setLightBackground = (
	attributes: ColorAttributes,
	changes: { background?: string; gradient?: string },
	supportsBackgroundGradient: boolean
): ColorAttributes => {
	const { className, style, newspackDark } = attributes;
	const light = getLightColors( attributes );
	const next = { background: light.background, gradient: light.gradient, ...changes };
	// Without `style.background`, a color and a gradient replace each other.
	if ( ! supportsBackgroundGradient ) {
		if ( 'gradient' in changes && changes.gradient ) {
			next.background = undefined;
		} else if ( 'background' in changes ) {
			next.gradient = undefined;
		}
	}

	const backgroundSlug = getPresetSlug( next.background, 'color' );
	const gradientSlug = getPresetSlug( next.gradient, 'gradient' );
	const nextStyle: Style = {
		...style,
		color: {
			...style?.color,
			background: backgroundSlug ? undefined : next.background,
			gradient: supportsBackgroundGradient || gradientSlug ? undefined : next.gradient,
		},
	};
	if ( supportsBackgroundGradient && ! isTextGradient( style ) ) {
		nextStyle.background = { ...style?.background, gradient: next.gradient };
	}

	const result: ColorAttributes = {
		style: cleanEmptyObject( nextStyle ),
		backgroundColor: backgroundSlug,
		gradient: supportsBackgroundGradient ? undefined : gradientSlug,
	};
	// Core swaps the generated class for a saved one when it moves a gradient
	// from `style.color` to `style.background`, and drops it with the gradient.
	if ( supportsBackgroundGradient && style?.color?.gradient && next.gradient ) {
		result.className = [ withoutBackgroundClass( className ), 'has-background' ].filter( Boolean ).join( ' ' );
	} else if ( ! next.gradient && className?.split( ' ' ).includes( 'has-background' ) ) {
		result.className = withoutBackgroundClass( className );
	}
	result.newspackDark = updateDarkColors( newspackDark, {
		keepLight: shouldKeepLight( { ...attributes, ...result }, newspackDark ),
	} );
	return result;
};

/**
 * Attributes after a dark color changes. Clearing the last dark background of
 * a block with a palette background pins it again, as it was before the dark
 * one was set.
 *
 * @param attributes The block's attributes.
 * @param key        The color to change.
 * @param value      The new color, or undefined to clear it.
 */
export const setDarkColor = ( attributes: ColorAttributes, key: DarkColorKey, value?: string ): ColorAttributes => {
	const next = updateDarkColors( attributes.newspackDark, { [ key ]: value } );
	if ( key === 'text' ) {
		return { newspackDark: next };
	}
	return { newspackDark: updateDarkColors( next, { keepLight: shouldKeepLight( attributes, next ) } ) };
};

/**
 * Whether a block has the footer class and a background that is a dark color
 * of the light palette, which keeps that palette on a dark page instead of
 * turning light.
 */
export const isDarkSurface = ( attributes: ColorAttributes, darkSlugs = getConfig().darkSlugs ): boolean => {
	if ( ! attributes.className?.split( /\s+/ ).includes( FOOTER_CLASS ) ) {
		return false;
	}
	const slug = attributes.backgroundColor || getPaletteSlug( attributes.style?.color?.background );
	return !! slug && !! darkSlugs?.includes( slug );
};

/**
 * Whether a block keeps its light colors on a dark page.
 *
 * @param name       The block name.
 * @param attributes The block's attributes.
 * @param darkSlugs  The light palette's dark slugs, live from Styles when it changed.
 */
export const isPinned = ( name: string, attributes: ColorAttributes, darkSlugs = getConfig().darkSlugs ): boolean => {
	if ( name === ALWAYS_LIGHT_BLOCK ) {
		return true;
	}
	const { newspackDark: dark } = attributes;
	if ( dark?.background || dark?.gradient ) {
		return false;
	}
	const kind = getBackgroundKind( attributes );
	return kind === 'custom' || ( kind === 'palette' && ( !! dark?.keepLight || isDarkSurface( attributes, darkSlugs ) ) );
};

/**
 * Whether a block is pinned because it is a dark surface, and not for a color
 * with no dark version.
 */
export const isDarkSurfacePin = ( name: string, attributes: ColorAttributes, darkSlugs = getConfig().darkSlugs ): boolean =>
	name !== ALWAYS_LIGHT_BLOCK &&
	! attributes.newspackDark?.background &&
	! attributes.newspackDark?.gradient &&
	getBackgroundKind( attributes ) === 'palette' &&
	isDarkSurface( attributes, darkSlugs );

/**
 * Whether a pinned block has a palette background it could follow in dark.
 */
export const canUseDarkPalette = ( name: string, attributes: ColorAttributes, darkSlugs = getConfig().darkSlugs ): boolean =>
	isPinned( name, attributes, darkSlugs ) &&
	! isPinned( name, { ...attributes, newspackDark: updateDarkColors( attributes.newspackDark, { keepLight: false } ) }, darkSlugs );

/**
 * Whether a block has a text color with no dark version.
 */
export const hasLightOnlyText = ( attributes: ColorAttributes ): boolean => {
	const { text } = getLightColors( attributes );
	return !! text && ! followsPalette( text ) && ! attributes.newspackDark?.text;
};

/**
 * Whether a gradient clipped to the text has no dark version.
 */
export const hasLightOnlyTextGradient = ( { style, newspackDark }: ColorAttributes ): boolean =>
	isTextGradient( style ) && !! style?.background?.gradient && ! newspackDark?.gradient;

/**
 * A stored dark color as CSS. A palette color in a Dark row is the swatch the
 * author saw, so it resolves to the light palette's value.
 */
export const toCssValue = ( value: string ): string => {
	const color = getPresetSlug( value, 'color' );
	if ( color ) {
		return `var(--newspack--light--${ color }, var(--wp--preset--color--${ color }))`;
	}
	const gradient = getPresetSlug( value, 'gradient' );
	return gradient ? `var(--wp--preset--gradient--${ gradient })` : value;
};

/**
 * The classes and custom properties that the dark styles read from a block's
 * wrapper. Blocks without Dark rows can still be pinned.
 */
export const getDarkWrapperProps = (
	name: string,
	attributes: ColorAttributes,
	hasDarkRows: boolean,
	darkSlugs = getConfig().darkSlugs
): { className: string; style: Record< string, string > } => {
	const classes: string[] = [];
	const style: Record< string, string > = {};
	if ( isPinned( name, attributes, darkSlugs ) ) {
		classes.push( 'newspack-keep-light' );
		if ( isDarkSurfacePin( name, attributes, darkSlugs ) ) {
			classes.push( DARK_SURFACE_CLASS );
		}
	}
	if ( hasDarkRows ) {
		DARK_KEYS.forEach( key => {
			const value = attributes.newspackDark?.[ key ];
			if ( value ) {
				classes.push( `has-newspack-dark-${ key }` );
				style[ `--newspack--dark--${ key }` ] = toCssValue( value );
			}
		} );
	}
	return { className: classes.join( ' ' ), style };
};
