/**
 * Newspack > Settings > Theme and Brand > The site's logos, on a block theme.
 */

/**
 * Internal dependencies
 */
import { LogoSet, SLOTS } from '../../../../../shared/logos';
import type { LogoImage, LogoImages, LogoSlot, TileColors } from '../../../../../shared/logos';

const KEYS = {
	logo: 'custom_logo',
	'logo-reversed': 'newspack_logo_reversed',
	alt: 'newspack_logo_alt',
	'alt-reversed': 'newspack_logo_alt_reversed',
} as const satisfies Record< LogoSlot, keyof ThemeMods >;

type LogoKey = ( typeof KEYS )[ LogoSlot ];

const toImage = ( value?: ThemeModLogo ) => ( value && typeof value === 'object' && value.id && value.url ? ( value as LogoImage ) : null );

/**
 * The logos of the site, kept in the settings form until it is saved.
 *
 * @param props                Component props.
 * @param props.themeMods      The form's values. Only the four logos are read.
 * @param props.onUpdate       Called with the logos that changed.
 * @param props.tileColors     Colors behind the thumbnails.
 * @param props.isLogoOptional Whether the main logo can be removed.
 */
export default function SiteLogos( {
	themeMods,
	onUpdate,
	tileColors,
	isLogoOptional,
}: {
	themeMods: Partial< Pick< ThemeMods, LogoKey > >;
	onUpdate: ( changes: Partial< Pick< ThemeMods, LogoKey > > ) => void;
	tileColors?: TileColors;
	isLogoOptional?: boolean;
} ) {
	const logos: LogoImages = Object.fromEntries( SLOTS.map( slot => [ slot, toImage( themeMods[ KEYS[ slot ] ] ) ] ) );

	return (
		<LogoSet
			logos={ logos }
			onChange={ changes =>
				onUpdate( Object.fromEntries( Object.entries( changes ).map( ( [ slot, image ] ) => [ KEYS[ slot as LogoSlot ], image ] ) ) )
			}
			tileColors={ tileColors }
			isLogoOptional={ isLogoOptional }
		/>
	);
}
