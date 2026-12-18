/**
 * Border radius as stored in block attributes: a single CSS value, or a
 * per-corner object of CSS values.
 */
type AvatarBorderRadius = string | number | Record< string, string | number >;

/**
 * Attributes of the Avatar block (size and linkToAuthorArchive have
 * block.json defaults, so they are always present).
 */
export type AvatarAttributes = {
	size: number;
	linkToAuthorArchive: boolean;
	hideOnSponsoredPosts?: boolean;
	className?: string;
	userId?: number;
	style?: {
		border?: {
			radius?: AvatarBorderRadius;
		};
	};
};

/**
 * How far each overlapped avatar covers the previous one, as a fraction of the
 * avatar size. Matches the negative margin in style.scss.
 */
const OVERLAP = 0.175;

/**
 * Gap in pixels between overlapped avatars.
 */
const OVERLAP_GAP = 2;

const roundTo2 = ( value: number ): number => ( Math.sign( value ) * Math.round( Math.abs( value ) * 100 ) ) / 100;

/**
 * Build the SVG mask data URL for one overlap direction.
 *
 * @param imageSize  Avatar size in pixels.
 * @param cutoutX    Left edge of the cutout, in the avatar's coordinates.
 * @param cutoutSize Width and height of the cutout.
 * @param cutoutRx   Corner radius of the cutout.
 * @return CSS url() value.
 */
const getOverlapMaskUrl = ( imageSize: number, cutoutX: number, cutoutSize: number, cutoutRx: number ): string => {
	// An internal <mask> uses luminance (white=visible, black=hidden), then a white rect is painted
	// through it, so the result has real alpha transparency for CSS mask-image's default alpha mode.
	const svg =
		`<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 ${ imageSize } ${ imageSize }'>` +
		`<defs><mask id='m'><rect width='${ imageSize }' height='${ imageSize }' fill='white'/>` +
		`<rect x='${ cutoutX }' y='${ -OVERLAP_GAP }' width='${ cutoutSize }' height='${ cutoutSize }' rx='${ cutoutRx }' ry='${ cutoutRx }' fill='black'/>` +
		`</mask></defs>` +
		`<rect width='${ imageSize }' height='${ imageSize }' fill='white' mask='url(#m)'/>` +
		`</svg>`;

	return `url("data:image/svg+xml,${ encodeURIComponent( svg ) }")`;
};

/**
 * Whether the avatars overlap. Overlapped is the default style, so every
 * block overlaps unless it uses the Spaced style, including blocks saved
 * with a style class that is no longer registered.
 *
 * @param className Block class names.
 * @return True when the avatars overlap.
 */
const isOverlapped = ( className = '' ): boolean => ! className.split( ' ' ).includes( 'is-style-spaced' );

/**
 * Generate the --overlap-mask and --overlap-mask-rtl CSS custom properties for
 * the overlapped avatar style.
 *
 * Builds an SVG mask that cuts the next avatar's shape, grown by a 2px gap on
 * every side, out of the previous avatar, where the next avatar overlaps it.
 * The cutout's <rect rx="..."> follows the actual border-radius. The RTL
 * variant mirrors the cutout to the left edge.
 *
 * @param attrs Block attributes.
 * @return Style object with both properties, or empty object if not applicable.
 */
export const getOverlapMaskStyle = ( attrs: AvatarAttributes ): Record< string, string > => {
	if ( ! isOverlapped( attrs.className ) ) {
		return {};
	}

	let radius: AvatarBorderRadius | undefined = attrs?.style?.border?.radius ?? '100%';

	// Per-corner object: use the value if all corners are the same.
	if ( typeof radius === 'object' ) {
		const values = Object.values( radius );
		if ( new Set( values ).size === 1 ) {
			radius = values[ 0 ];
		} else {
			return {};
		}
	}

	if ( typeof radius !== 'string' || ! /^-?\d*\.?\d/.test( radius ) ) {
		return {};
	}

	const imageSize = attrs.size || 48;
	const cutoutSize = imageSize + 2 * OVERLAP_GAP;
	let radiusPx;

	if ( radius.endsWith( '%' ) ) {
		radiusPx = ( parseFloat( radius ) / 100 ) * imageSize;
	} else if ( radius.endsWith( 'rem' ) || radius.endsWith( 'em' ) ) {
		// Approximate em/rem using the 16px browser default base font size.
		radiusPx = parseFloat( radius ) * 16;
	} else {
		// px or plain number.
		radiusPx = parseFloat( radius );
	}

	if ( ! Number.isFinite( radiusPx ) ) {
		return {};
	}

	const cutoutRx = roundTo2( Math.max( 0, Math.min( cutoutSize / 2, radiusPx + OVERLAP_GAP ) ) );
	const nextX = imageSize * ( 1 - OVERLAP );

	return {
		'--overlap-mask': getOverlapMaskUrl( imageSize, roundTo2( nextX - OVERLAP_GAP ), cutoutSize, cutoutRx ),
		'--overlap-mask-rtl': getOverlapMaskUrl( imageSize, roundTo2( -nextX - OVERLAP_GAP ), cutoutSize, cutoutRx ),
	};
};
