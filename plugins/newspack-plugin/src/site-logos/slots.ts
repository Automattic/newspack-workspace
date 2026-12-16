/**
 * The site's logos and the order in which one stands in for another.
 *
 * Keep in sync with includes/class-site-logos.php.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

export type LogoSlot = 'logo' | 'logo-reversed' | 'alt' | 'alt-reversed';

export type LogoImage = {
	id: number;
	url: string;
	width?: number | null;
	height?: number | null;
	alt?: string;
};

export type LogoImages = Partial< Record< LogoSlot, LogoImage | null > >;

export const MAIN_SLOTS: LogoSlot[] = [ 'logo', 'logo-reversed' ];
export const ALT_SLOTS: LogoSlot[] = [ 'alt', 'alt-reversed' ];
export const SLOTS: LogoSlot[] = [ ...MAIN_SLOTS, ...ALT_SLOTS ];

const FALLBACKS: Record< LogoSlot, LogoSlot[] > = {
	logo: [ 'logo-reversed' ],
	'logo-reversed': [ 'logo' ],
	alt: [ 'logo' ],
	'alt-reversed': [ 'logo-reversed', 'alt', 'logo' ],
};

const COUNTERPARTS: Record< LogoSlot, LogoSlot > = {
	logo: 'logo-reversed',
	'logo-reversed': 'logo',
	alt: 'alt-reversed',
	'alt-reversed': 'alt',
};

export const isReversed = ( slot: LogoSlot ) => slot === 'logo-reversed' || slot === 'alt-reversed';

export const getCounterpart = ( slot: LogoSlot ) => COUNTERPARTS[ slot ];

/**
 * The slot whose logo shows for a slot: the slot itself, or the closest one that is set.
 *
 * @param logos The site's logos.
 * @param slot  The slot.
 * @return The slot, or undefined when no logo is set.
 */
export const resolveSlot = ( logos: LogoImages, slot: LogoSlot ) => [ slot, ...FALLBACKS[ slot ] ].find( candidate => logos[ candidate ]?.url );

export const hasAltLogo = ( logos: LogoImages ) => ALT_SLOTS.some( slot => logos[ slot ]?.url );

export const getSlotLabel = ( slot: LogoSlot ) =>
	( {
		logo: __( 'Logo', 'newspack-plugin' ),
		'logo-reversed': __( 'Logo, reversed', 'newspack-plugin' ),
		alt: __( 'Alt logo', 'newspack-plugin' ),
		'alt-reversed': __( 'Alt logo, reversed', 'newspack-plugin' ),
	} )[ slot ];
