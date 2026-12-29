/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { InspectorControls, useSettings } from '@wordpress/block-editor';
import {
	RangeControl,
	ToggleControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControl as ToggleGroupControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToolsPanel as ToolsPanel,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToolsPanelItem as ToolsPanelItem,
} from '@wordpress/components';

/**
 * Internal dependencies
 */
import { ALT_SLOTS, LogoPicker, MAIN_SLOTS, hasAltLogo } from '../../site-logos';
import type { LogoImage, LogoImages, LogoSlot } from '../../site-logos';
import { DEFAULT_WIDTH, MAX_WIDTH, MIN_WIDTH } from './constants';
import type { SiteLogoAttributes } from './types';

type InspectorProps = {
	attributes: SiteLogoAttributes;
	setAttributes: ( attributes: Partial< SiteLogoAttributes > ) => void;
	clientId: string;
	logos: LogoImages;
	onChangeLogo?: ( slot: LogoSlot, image: LogoImage | null ) => void;
	canSwitch: boolean;
	showsTitle?: boolean;
};

export default function Inspector( { attributes, setAttributes, clientId, logos, onChangeLogo, canSwitch, showsTitle = false }: InspectorProps ) {
	const onSelectLogo = ( slot: LogoSlot ) => setAttributes( { logo: slot } );
	const { logo, inDarkMode, width, isLink, linkTarget } = attributes;
	const [ palette ] = useSettings( 'color.palette' ) as [ { slug: string; color: string }[] | undefined ];
	const getColor = ( slug: string ) => palette?.find( color => color.slug === slug )?.color;
	const linkLabel = showsTitle ? __( 'Link to Home', 'newspack-plugin' ) : __( 'Link image to home', 'newspack-plugin' );

	const renderPicker = ( slots: LogoSlot[], label: string ) => (
		<div role="group" aria-label={ label }>
			<LogoPicker
				slots={ slots }
				logos={ logos }
				selected={ logo }
				onSelect={ onSelectLogo }
				onChange={ onChangeLogo }
				tileColors={ { light: getColor( 'base' ), dark: getColor( 'contrast' ) } }
			/>
		</div>
	);

	return (
		<InspectorControls>
			<ToolsPanel
				label={ __( 'Logo', 'newspack-plugin' ) }
				panelId={ clientId }
				resetAll={ () => setAttributes( { logo: 'logo', inDarkMode: 'switch' } ) }
			>
				<ToolsPanelItem
					panelId={ clientId }
					isShownByDefault
					label={ __( 'Logo', 'newspack-plugin' ) }
					hasValue={ () => logo === 'logo-reversed' }
					onDeselect={ () => onSelectLogo( 'logo' ) }
				>
					{ renderPicker( MAIN_SLOTS, __( 'Logo', 'newspack-plugin' ) ) }
				</ToolsPanelItem>
				<ToolsPanelItem
					panelId={ clientId }
					isShownByDefault={ hasAltLogo( logos ) }
					label={ __( 'Alt logo', 'newspack-plugin' ) }
					hasValue={ () => ALT_SLOTS.includes( logo ) }
					onDeselect={ () => onSelectLogo( 'logo' ) }
				>
					{ renderPicker( ALT_SLOTS, __( 'Alt logo', 'newspack-plugin' ) ) }
				</ToolsPanelItem>
				<p className="newspack-logos__help">
					{ onChangeLogo
						? __(
								'These logos are shared across your site, and are also set in Settings, Theme and Brand. Only Logo is required: an empty one shows the closest one that’s set.',
								'newspack-plugin'
						  )
						: __( 'These logos are shared across your site. An administrator can change them.', 'newspack-plugin' ) }
				</p>
				{ canSwitch && ! showsTitle && (
					<ToolsPanelItem
						panelId={ clientId }
						isShownByDefault
						label={ __( 'In dark mode', 'newspack-plugin' ) }
						hasValue={ () => inDarkMode !== 'switch' }
						onDeselect={ () => setAttributes( { inDarkMode: 'switch' } ) }
					>
						<ToggleGroupControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							isBlock
							label={ __( 'In dark mode', 'newspack-plugin' ) }
							help={ __( 'Switch shows the other version when the site is dark. Keep suits a logo on a photo.', 'newspack-plugin' ) }
							value={ inDarkMode }
							onChange={ value => setAttributes( { inDarkMode: value === 'keep' ? 'keep' : 'switch' } ) }
						>
							<ToggleGroupControlOption value="switch" label={ __( 'Switch', 'newspack-plugin' ) } />
							<ToggleGroupControlOption value="keep" label={ __( 'Keep', 'newspack-plugin' ) } />
						</ToggleGroupControl>
					</ToolsPanelItem>
				) }
			</ToolsPanel>
			<ToolsPanel
				label={ __( 'Settings', 'newspack-plugin' ) }
				panelId={ clientId }
				resetAll={ () => setAttributes( { width: undefined, isLink: true, linkTarget: '_self' } ) }
			>
				{ ! showsTitle && (
					<ToolsPanelItem
						panelId={ clientId }
						isShownByDefault
						label={ __( 'Image width', 'newspack-plugin' ) }
						hasValue={ () => !! width }
						onDeselect={ () => setAttributes( { width: undefined } ) }
					>
						<RangeControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __( 'Image width', 'newspack-plugin' ) }
							min={ MIN_WIDTH }
							max={ MAX_WIDTH }
							value={ width ?? DEFAULT_WIDTH }
							onChange={ value => setAttributes( { width: value } ) }
						/>
					</ToolsPanelItem>
				) }
				<ToolsPanelItem
					panelId={ clientId }
					isShownByDefault
					label={ linkLabel }
					hasValue={ () => ! isLink }
					onDeselect={ () => setAttributes( { isLink: true } ) }
				>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ linkLabel }
						checked={ isLink }
						onChange={ value => setAttributes( { isLink: value } ) }
					/>
				</ToolsPanelItem>
				{ isLink && (
					<ToolsPanelItem
						panelId={ clientId }
						isShownByDefault
						label={ __( 'Open in new tab', 'newspack-plugin' ) }
						hasValue={ () => linkTarget === '_blank' }
						onDeselect={ () => setAttributes( { linkTarget: '_self' } ) }
					>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __( 'Open in new tab', 'newspack-plugin' ) }
							checked={ linkTarget === '_blank' }
							onChange={ value => setAttributes( { linkTarget: value ? '_blank' : '_self' } ) }
						/>
					</ToolsPanelItem>
				) }
			</ToolsPanel>
		</InspectorControls>
	);
}
