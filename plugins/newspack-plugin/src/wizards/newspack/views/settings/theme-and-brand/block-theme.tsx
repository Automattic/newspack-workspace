/**
 * Newspack > Settings > Theme and Brand > What still applies to a block theme.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useInstanceId } from '@wordpress/compose';
import {
	ColorIndicator,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControl as ToggleGroupControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption,
	VisuallyHidden,
} from '@wordpress/components';
import { Stack, Text } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { Handoff } from '../../../../../../packages/components/src';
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

function Palette( { label, colors }: { label: string; colors: BlockThemeColor[] } ) {
	const id = useInstanceId( Palette, 'newspack-theme-brand-palette' );
	return (
		<Stack direction="column" gap="sm">
			{ /* eslint-disable-next-line jsx-a11y/heading-has-content -- content is supplied via the Text children through @wordpress/ui's render prop. */ }
			<Text variant="heading-sm" render={ <h3 id={ id } className="newspack-theme-brand__label" /> }>
				{ label }
			</Text>
			<Stack direction="row" gap="md" wrap="wrap" role="list" aria-labelledby={ id }>
				{ colors.map( ( { slug, name, color } ) => (
					<span key={ slug } role="listitem" title={ name }>
						<ColorIndicator className="newspack-theme-brand__swatch" colorValue={ color } />
						<VisuallyHidden>{ name }</VisuallyHidden>
					</span>
				) ) }
			</Stack>
		</Stack>
	);
}

/**
 * The site's palettes and fonts, to look at.
 *
 * @param props            Component props.
 * @param props.styles     The theme's colors and fonts.
 * @param props.isDarkMode Whether dark mode is on.
 */
export function ColorsAndFonts( { styles, isDarkMode }: { styles: BlockThemeStyles; isDarkMode: boolean } ) {
	const dark = isDarkMode ? styles.dark : null;
	return (
		<>
			<Palette label={ dark ? __( 'Theme (Light)', 'newspack-plugin' ) : __( 'Theme', 'newspack-plugin' ) } colors={ styles.light } />
			{ dark && <Palette label={ __( 'Theme (Dark)', 'newspack-plugin' ) } colors={ dark } /> }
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
