/**
 * WordPress dependencies
 */
import { getBlockSupport, getBlockType } from '@wordpress/blocks';

export type ColorRowSupport = {
	text: boolean;
	background: boolean;
	gradient: boolean;
	/** Gradients are stored in `style.background` and not in `style.color`. */
	backgroundGradient: boolean;
	/** Core offers a text gradient next to the background one, in one setting. */
	textGradient: boolean;
	/** The rows core shows before anything is set. */
	defaults: { text: boolean; background: boolean; gradient: boolean };
	contrast: boolean;
};

type ColorSupport = {
	text?: boolean;
	background?: boolean;
	gradients?: boolean;
	enableContrastChecker?: boolean;
	__experimentalSkipSerialization?: boolean | string[];
	__experimentalDefaultControls?: { text?: boolean; background?: boolean };
};

type BackgroundSupport = {
	gradient?: boolean;
	backgroundClip?: boolean | string[];
	__experimentalSkipSerialization?: boolean | string[];
	__experimentalDefaultControls?: { gradient?: boolean };
};

type BlockSettings = {
	supports?: { color?: unknown };
	attributes?: Record< string, unknown >;
	[ key: string ]: unknown;
};

/**
 * Give a block with color support the attribute its dark colors are stored in,
 * unless the block defines it.
 */
export const addDarkAttribute = ( settings: BlockSettings ): BlockSettings =>
	settings.supports?.color ? { ...settings, attributes: { newspackDark: { type: 'object' }, ...settings.attributes } } : settings;

const skipsColors = ( skip?: boolean | string[] ) =>
	Array.isArray( skip ) ? skip.some( feature => [ 'text', 'background', 'gradient', 'gradients' ].includes( feature ) ) : !! skip;

/**
 * What the Light and Dark rows can offer on a block, or null when the block
 * keeps core's color controls. Blocks that paint their colors somewhere other
 * than the wrapper keep them, except Button and blocks that render one, which
 * the dark styles cover.
 */
export const readColorRowSupport = (
	name: string,
	colorSupport: unknown,
	backgroundSupport: unknown,
	darkColorsSupport?: unknown
): ColorRowSupport | null => {
	if ( ! colorSupport || name === 'core/cover' ) {
		return null;
	}
	const color: ColorSupport = typeof colorSupport === 'object' ? colorSupport : {};
	const background: BackgroundSupport = backgroundSupport && typeof backgroundSupport === 'object' ? backgroundSupport : {};
	if (
		name !== 'core/button' &&
		darkColorsSupport !== 'button' &&
		( skipsColors( color.__experimentalSkipSerialization ) || skipsColors( background.__experimentalSkipSerialization ) )
	) {
		return null;
	}
	const support = {
		text: color.text !== false,
		background: color.background !== false,
		gradient: !! background.gradient || !! color.gradients,
		backgroundGradient: !! background.gradient,
		textGradient: !! background.gradient && !! background.backgroundClip,
		defaults: {
			text: !! color.__experimentalDefaultControls?.text,
			background: !! color.__experimentalDefaultControls?.background,
			gradient: !! ( background.__experimentalDefaultControls?.gradient ?? color.__experimentalDefaultControls?.background ),
		},
		contrast: color.enableContrastChecker !== false,
	};
	return support.text || support.background || support.gradient ? support : null;
};

const cache = new Map< string, ColorRowSupport | null >();

/**
 * The color rows a registered block can have. Cached, since a settings filter
 * reads it for every block in the canvas.
 */
export const getColorRowSupport = ( name: string ): ColorRowSupport | null => {
	if ( ! cache.has( name ) ) {
		if ( ! getBlockType( name ) ) {
			return null;
		}
		cache.set(
			name,
			readColorRowSupport(
				name,
				getBlockSupport( name, 'color' ),
				getBlockSupport( name, 'background' ),
				getBlockSupport( name, 'newspackDarkColors' )
			)
		);
	}
	return cache.get( name ) ?? null;
};
