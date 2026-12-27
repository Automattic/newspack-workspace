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

const skipsColors = ( skip?: boolean | string[] ) =>
	Array.isArray( skip ) ? skip.some( feature => [ 'text', 'background', 'gradient', 'gradients' ].includes( feature ) ) : !! skip;

/**
 * What the Light and Dark rows can offer on a block, or null when the block
 * keeps core's color controls. Blocks that paint their colors somewhere other
 * than the wrapper keep them, except Button, which the dark styles cover.
 */
export const readColorRowSupport = ( name: string, colorSupport: unknown, backgroundSupport: unknown ): ColorRowSupport | null => {
	if ( ! colorSupport || name === 'core/cover' ) {
		return null;
	}
	const color: ColorSupport = typeof colorSupport === 'object' ? colorSupport : {};
	const background: BackgroundSupport = backgroundSupport && typeof backgroundSupport === 'object' ? backgroundSupport : {};
	if (
		name !== 'core/button' &&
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
		cache.set( name, readColorRowSupport( name, getBlockSupport( name, 'color' ), getBlockSupport( name, 'background' ) ) );
	}
	return cache.get( name ) ?? null;
};
