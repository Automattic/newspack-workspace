/**
 * Newspack > Settings > Theme and Brand > What still applies to a block theme.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useInstanceId } from '@wordpress/compose';
import {
	Notice,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControl as ToggleGroupControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption,
} from '@wordpress/components';
import { Stack, Text } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { Handoff } from '../../../../../../packages/components/src';
import ColorSwatch from './color-swatch';
import { isSameColor } from '../additional-brands/palette';
import useDarkPalette from '../additional-brands/use-dark-palette';
import './style.scss';

/**
 * The dark mode setting.
 *
 * @param props             Component props.
 * @param props.isEnabled   Whether dark mode is on.
 * @param props.isAvailable Whether the site has light colors to make a dark version of.
 * @param props.onChange    Called with the new value.
 */
export function DarkMode( {
	isEnabled,
	isAvailable,
	onChange,
}: {
	isEnabled: boolean;
	isAvailable: boolean;
	onChange: ( isEnabled: boolean ) => void;
} ) {
	return (
		<ToggleGroupControl
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			isBlock
			hideLabelFromVision
			label={ __( 'Dark mode', 'newspack-plugin' ) }
			help={
				isAvailable
					? __( 'Disabled shows the light site to every reader.', 'newspack-plugin' )
					: __( 'Your site’s colors are already dark, so every reader sees the same site.', 'newspack-plugin' )
			}
			value={ isEnabled ? 'on' : 'off' }
			onChange={ value => onChange( value === 'on' ) }
		>
			<ToggleGroupControlOption value="on" label={ __( 'Enabled', 'newspack-plugin' ) } />
			<ToggleGroupControlOption value="off" label={ __( 'Disabled', 'newspack-plugin' ) } />
		</ToggleGroupControl>
	);
}

/**
 * The palettes the screen starts from: the site's saved light colors and its dark picks.
 *
 * @param styles The theme's colors and fonts, as saved.
 */
export const getSavedPalette = ( styles: BlockThemeStyles ): BlockThemePalette => ( {
	light: Object.fromEntries( styles.light.map( ( { slug, color } ) => [ slug, color ] ) ),
	dark: { ...( styles.dark_picks || {} ) },
} );

const isSamePalette = ( a: BlockThemePalette, b: BlockThemePalette ) => JSON.stringify( a ) === JSON.stringify( b );

/**
 * Change one color of a palette, keeping the saved spelling of a color that is the same.
 *
 * @param colors The colors keyed by slug.
 * @param saved  The saved colors keyed by slug.
 * @param slug   Color to change.
 * @param color  New color; an empty value removes it.
 */
const withColor = ( colors: Record< string, string >, saved: Record< string, string >, slug: string, color: string ) => {
	const next = { ...colors };
	if ( color ) {
		next[ slug ] = isSameColor( color, saved[ slug ] ) ? saved[ slug ] : color;
	} else {
		delete next[ slug ];
	}
	return next;
};

function Palette( {
	label,
	colors,
	isChanged,
	changedLabel,
	onChange,
}: {
	label: string;
	colors: BlockThemeColor[];
	isChanged: ( slug: string ) => boolean;
	changedLabel: string;
	onChange: ( slug: string, color: string ) => void;
} ) {
	const id = useInstanceId( Palette, 'newspack-theme-brand-palette' );
	return (
		<Stack direction="column" gap="sm">
			{ /* eslint-disable-next-line jsx-a11y/heading-has-content -- content is supplied via the Text children through @wordpress/ui's render prop. */ }
			<Text variant="heading-sm" render={ <h3 id={ id } className="newspack-theme-brand__label" /> }>
				{ label }
			</Text>
			<Stack direction="row" gap="md" wrap="wrap" role="list" aria-labelledby={ id }>
				{ colors.map( ( { slug, name, color } ) => (
					<div key={ slug } role="listitem">
						<ColorSwatch
							name={ name }
							color={ color }
							isChanged={ isChanged( slug ) }
							changedLabel={ changedLabel }
							onChange={ value => onChange( slug, value ) }
						/>
					</div>
				) ) }
			</Stack>
		</Stack>
	);
}

/**
 * The site's palettes, to change here, and its fonts, to change in Styles.
 *
 * @param props            Component props.
 * @param props.styles     The theme's colors and fonts, as saved.
 * @param props.palette    The palettes as edited on screen.
 * @param props.isDarkMode Whether dark mode is on.
 * @param props.onChange   Called with the edited palettes.
 */
export function ColorsAndFonts( {
	styles,
	palette,
	isDarkMode,
	onChange,
}: {
	styles: BlockThemeStyles;
	palette: BlockThemePalette;
	isDarkMode: boolean;
	onChange: ( palette: BlockThemePalette ) => void;
} ) {
	const saved = getSavedPalette( styles );
	const isEdited = ! isSamePalette( palette, saved );
	const live = useDarkPalette( isDarkMode && isEdited ? palette.light : null, palette.dark );
	const savedDark = styles.dark ? Object.fromEntries( styles.dark.map( ( { slug, color } ) => [ slug, color ] ) ) : null;
	const isLive = isEdited && !! live.palette;
	const generated = isLive ? live.palette : savedDark;
	const dark = isDarkMode && ! ( isLive && live.isDarkBase ) ? generated : null;

	const light = styles.light.map( color => ( { ...color, color: palette.light[ color.slug ] ?? color.color } ) );
	const defaults = Object.fromEntries( styles.light.map( ( { slug, default: start = '' } ) => [ slug, start ] ) );

	return (
		<>
			<Palette
				label={ dark ? __( 'Theme (Light)', 'newspack-plugin' ) : __( 'Theme', 'newspack-plugin' ) }
				colors={ light }
				isChanged={ slug => !! defaults[ slug ] && ! isSameColor( palette.light[ slug ], defaults[ slug ] ) }
				changedLabel={ __( 'Changed from the theme’s color', 'newspack-plugin' ) }
				onChange={ ( slug, color ) =>
					onChange( { ...palette, light: withColor( palette.light, saved.light, slug, color || defaults[ slug ] || saved.light[ slug ] ) } )
				}
			/>
			{ isDarkMode && isEdited && live.hasError && (
				<Notice status="error" isDismissible={ false }>
					{ __( 'Couldn’t work out the dark colors. Save to keep your light colors, then try again.', 'newspack-plugin' ) }
				</Notice>
			) }
			{ dark && (
				<Palette
					label={ __( 'Theme (Dark)', 'newspack-plugin' ) }
					colors={ light.map( color => ( { ...color, color: palette.dark[ color.slug ] ?? dark[ color.slug ] ?? color.color } ) ) }
					isChanged={ slug => slug in palette.dark }
					changedLabel={ __( 'Picked for dark mode', 'newspack-plugin' ) }
					onChange={ ( slug, color ) => onChange( { ...palette, dark: withColor( palette.dark, saved.dark, slug, color ) } ) }
				/>
			) }
			{ styles.fonts.length > 0 && (
				<Stack direction="column" gap="sm">
					{ /* eslint-disable-next-line jsx-a11y/heading-has-content -- content is supplied via the Text children through @wordpress/ui's render prop. */ }
					<Text variant="heading-sm" render={ <h3 className="newspack-theme-brand__label" /> }>
						{ __( 'Fonts', 'newspack-plugin' ) }
					</Text>
					<Text variant="body-md">{ styles.fonts.join( ', ' ) }</Text>
				</Stack>
			) }
		</>
	);
}

/**
 * A link to the Site Editor's Styles, which shows a banner to come back.
 */
export const OpenStyles = () => (
	// The section header stretches its children.
	<div>
		<Handoff
			url="site-editor.php?p=%2Fstyles"
			showOnBlockEditor
			bannerText={ __( 'Change your site’s colors and fonts in Styles.', 'newspack-plugin' ) }
			bannerButtonText={ __( 'Back to Theme and Brand', 'newspack-plugin' ) }
		>
			{ __( 'Open Styles', 'newspack-plugin' ) }
		</Handoff>
	</div>
);
