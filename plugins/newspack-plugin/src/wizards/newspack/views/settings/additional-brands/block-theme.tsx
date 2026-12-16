/**
 * Brand logos, colors, dark mode, menus, header, footer and sidebar on block themes.
 *
 * Brands use the main site's menus and template parts unless they pick another existing one
 * here. "Copy" makes a regular menu or template part named "… [Brand]" and selects it; saving
 * the brand applies the choice.
 */

/**
 * WordPress dependencies.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { useInstanceId } from '@wordpress/compose';
import { Fragment, createInterpolateElement, useState } from '@wordpress/element';
import {
	ColorIndicator,
	ColorPicker,
	Dropdown,
	Notice,
	SelectControl,
	__experimentalDropdownContentWrapper as DropdownContentWrapper, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControl as ToggleGroupControl, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption, // eslint-disable-line @wordpress/no-unsafe-wp-apis
} from '@wordpress/components';

import { Stack, Text } from '@wordpress/ui';
import classnames from 'classnames';
import { reset as resetIcon } from '@wordpress/icons';

/**
 * Internal dependencies.
 */
import { Button, SplitSection, useConfirmDialog } from '../../../../../../packages/components/src';
import { formatList } from '../../../../utils';
import SiteLogos from '../theme-and-brand/site-logos';
import { getKnownDarkColors, getLightColors, getLightPicks, withPick } from './palette';
import type { Picks, ThemeColor } from './palette';
import useDarkPalette from './use-dark-palette';
import useSiteDarkMode from './use-site-dark-mode';

const blockThemeData: BlockThemeData | null = window.newspackSettings[ 'additional-brands' ].sections.additionalBrands.blockTheme || null;

export const isBlockTheme = Boolean( blockThemeData );

// Older versions of the brands plugin store one logo per brand.
export const hasLogoSet = Boolean( blockThemeData?.hasLogoSet );

type UpdateMeta = ( meta: Partial< Brand[ 'meta' ] > ) => void;

type SectionProps = {
	brand: Brand;
	brands: Brand[];
	updateMeta: UpdateMeta;
	wizardApiFetch: WizardApiFetch;
};

/**
 * Block theme brand meta comes back from REST as an empty array when nothing is saved.
 *
 * @param value Saved value.
 */
const asRecord = < T, >( value: unknown ): Record< string, T > =>
	value && ! Array.isArray( value ) && 'object' === typeof value ? ( value as Record< string, T > ) : {};

const partChoices = ( brand: Brand ) => asRecord< string >( brand.meta._block_theme_parts );
const menuChoices = ( brand: Brand ) => asRecord< number >( brand.meta._block_theme_menus );

/**
 * The part a brand shows in a slot instead of the main one, or '' for the main one.
 *
 * @param brand Brand.
 * @param slot  Slot.
 */
const ownPart = ( brand: Brand, slot: BlockThemeSlot ) => {
	const chosen = partChoices( brand )[ slot.slot ];
	return chosen && chosen !== slot.main && blockThemeData?.parts[ chosen ] ? chosen : '';
};

/**
 * The other brands, with the brand being edited as it is on screen.
 *
 * @param brand  Brand being edited.
 * @param brands All saved brands.
 */
const withEdited = ( brand: Brand, brands: Brand[] ) => [ brand, ...brands.filter( b => b.id !== brand.id ) ];

/**
 * Who else shows a template part or menu, for the help text under its picker.
 *
 * @param main   Whether the main site shows it.
 * @param others Names of the other brands showing it.
 */
const usageText = ( main: boolean, others: string[] ) => {
	if ( others.length ) {
		/* translators: %s: list of brand names. */
		return sprintf( __( 'Also used by %s.', 'newspack-plugin' ), formatList( others ) );
	}
	return main ? '' : __( 'Only this brand uses it.', 'newspack-plugin' );
};

/**
 * Who else shows a template part.
 *
 * @param slug   Part slug.
 * @param brand  Brand being edited.
 * @param brands All saved brands.
 */
const partUsage = ( slug: string, brand: Brand, brands: Brand[] ) => {
	const slots = blockThemeData?.slots || [];
	const main = slots.some( slot => slot.main === slug );
	const others = withEdited( brand, brands )
		.filter( b => b.id !== brand.id )
		.filter( b => slots.some( slot => ( ownPart( b, slot ) || slot.main ) === slug ) )
		.map( b => b.name );
	return usageText( main, others );
};

/**
 * The menus a brand shows: the ones in the main parts it uses, with its picks applied, and
 * the ones in its own parts.
 *
 * @param brand Brand.
 */
const shownMenus = ( brand: Brand ) => {
	const shown = new Set< number >();
	( blockThemeData?.slots || [] ).forEach( slot => {
		const own = ownPart( brand, slot );
		( blockThemeData?.parts[ own || slot.main ]?.navs || [] ).forEach( ( { id } ) => {
			shown.add( own ? id : menuChoices( brand )[ id ] || id );
		} );
	} );
	return shown;
};

/**
 * Who else shows a menu.
 *
 * @param id     Menu ID.
 * @param brand  Brand being edited.
 * @param brands All saved brands.
 */
const menuUsage = ( id: number, brand: Brand, brands: Brand[] ) => {
	const main = ( blockThemeData?.slots || [] ).some( slot => blockThemeData?.parts[ slot.main ]?.navs.some( nav => nav.id === id ) );
	const others = withEdited( brand, brands )
		.filter( b => b.id !== brand.id && shownMenus( b ).has( id ) )
		.map( b => b.name );
	return usageText( main, others );
};

/**
 * One color in the brand palette, shown as a swatch that opens a color picker.
 *
 * @param props           Props.
 * @param props.name      Color name.
 * @param props.color     Color the brand uses.
 * @param props.isChanged Whether the brand changed it from the starting color.
 * @param props.onChange  Sets the color; an empty value resets it.
 */
function BrandColorSwatch( {
	name,
	color,
	isChanged,
	onChange,
}: {
	name: string;
	color: string;
	isChanged: boolean;
	onChange: ( value: string ) => void;
} ) {
	return (
		<Dropdown
			className="newspack-brand__color"
			popoverProps={ { placement: 'bottom-start', shift: true } }
			renderToggle={ ( { isOpen, onToggle } ) => (
				<Button
					className={ classnames( 'newspack-brand__color-toggle', { 'is-changed': isChanged } ) }
					onClick={ onToggle }
					aria-expanded={ isOpen }
					label={ name }
					description={ isChanged ? __( 'Changed for this brand', 'newspack-plugin' ) : undefined }
					showTooltip
				>
					<ColorIndicator colorValue={ color } />
				</Button>
			) }
			renderContent={ () => (
				<DropdownContentWrapper paddingSize="medium">
					<Stack direction="column" gap="sm">
						<Stack direction="row" gap="sm" align="center" justify="space-between">
							<Text variant="body-md">{ name }</Text>
							<Button
								size="small"
								icon={ resetIcon }
								onClick={ () => onChange( '' ) }
								disabled={ ! isChanged }
								accessibleWhenDisabled
								/* translators: %s: color name. */
								label={ sprintf( __( 'Reset %s', 'newspack-plugin' ), name ) }
							/>
						</Stack>
						<ColorPicker color={ color } onChange={ onChange } />
					</Stack>
				</DropdownContentWrapper>
			) }
		/>
	);
}

/**
 * A brand's light and dark palettes, as it is on screen.
 *
 * @param brand       Brand.
 * @param themeColors Colors registered for brands; on block themes, the main site's palette.
 */
export function useBrandPalettes( brand: Brand, themeColors: ThemeColor[] ) {
	const { darkMode } = blockThemeData || {};
	const isSiteDarkModeOn = useSiteDarkMode( darkMode?.enabled );
	const light = blockThemeData ? getLightColors( brand, themeColors, blockThemeData ) : [];
	const darkPicks = asRecord< string >( brand.meta._block_theme_dark_palette );
	const {
		palette: dark,
		isDarkBase,
		hasError,
	} = useDarkPalette(
		isSiteDarkModeOn ? Object.fromEntries( light.map( ( { slug, color } ) => [ slug, color ] ) ) : null,
		getKnownDarkColors( light, darkMode?.palette || {}, darkPicks )
	);
	const hasDarkMode = isSiteDarkModeOn && brand.meta._dark_mode !== 'no' && ! isDarkBase;

	return { light, dark, darkPicks, isSiteDarkModeOn, isDarkBase, hasDarkMode, hasError };
}

type BrandPalettes = ReturnType< typeof useBrandPalettes >;

/**
 * Whether a brand takes part in the site's dark mode.
 *
 * @param props            Props.
 * @param props.brand      Brand.
 * @param props.palettes   The brand's palettes.
 * @param props.updateMeta Updates the brand meta.
 */
export function BlockThemeDarkMode( { brand, palettes, updateMeta }: Pick< SectionProps, 'brand' | 'updateMeta' > & { palettes: BrandPalettes } ) {
	return (
		<SplitSection.Root>
			<SplitSection.Header
				title={ __( 'Dark mode', 'newspack-plugin' ) }
				description={ __( 'Readers whose device is set to dark see this brand’s pages in its dark colors.', 'newspack-plugin' ) }
			/>
			<SplitSection.Content>
				<ToggleGroupControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					isBlock
					hideLabelFromVision
					label={ __( 'Dark mode for this brand', 'newspack-plugin' ) }
					help={
						palettes.isDarkBase
							? __( 'This brand’s colors are already dark, so every reader sees the same pages.', 'newspack-plugin' )
							: __(
									'Disabled shows this brand’s light colors to every reader. The rest of the site keeps dark mode.',
									'newspack-plugin'
							  )
					}
					value={ brand.meta._dark_mode === 'no' ? 'no' : 'yes' }
					onChange={ value => updateMeta( { _dark_mode: value === 'no' ? 'no' : 'yes' } ) }
				>
					<ToggleGroupControlOption value="yes" label={ __( 'Enabled', 'newspack-plugin' ) } />
					<ToggleGroupControlOption value="no" label={ __( 'Disabled', 'newspack-plugin' ) } />
				</ToggleGroupControl>
			</SplitSection.Content>
		</SplitSection.Root>
	);
}

// An ID is a logo that is still loading.
const toLogo = ( logo: BrandLogo | undefined ) => ( typeof logo === 'object' ? ( logo as ThemeModLogo ) : null );

/**
 * A brand's logos.
 *
 * @param props            Props.
 * @param props.brand      Brand.
 * @param props.palettes   The brand's palettes.
 * @param props.updateMeta Updates the brand meta.
 */
export function BlockThemeLogos( { brand, palettes, updateMeta }: Pick< SectionProps, 'brand' | 'updateMeta' > & { palettes: BrandPalettes } ) {
	const { light, dark, darkPicks, hasDarkMode } = palettes;
	return (
		<SplitSection.Root>
			<SplitSection.Header
				title={ __( 'Logos', 'newspack-plugin' ) }
				description={ __(
					'Site Logo blocks on this brand’s pages show these instead of the main site’s. An empty one shows the closest one this brand has. A brand with no logos shows the main site’s.',
					'newspack-plugin'
				) }
			/>
			<SplitSection.Content>
				<SiteLogos
					isLogoOptional
					themeMods={ {
						custom_logo: toLogo( brand.meta._logo ),
						newspack_logo_reversed: toLogo( brand.meta._logo_reversed ),
						newspack_logo_alt: toLogo( brand.meta._logo_alt ),
						newspack_logo_alt_reversed: toLogo( brand.meta._logo_alt_reversed ),
					} }
					onUpdate={ changes =>
						updateMeta( {
							...( 'custom_logo' in changes && { _logo: changes.custom_logo as BrandLogo } ),
							...( 'newspack_logo_reversed' in changes && { _logo_reversed: changes.newspack_logo_reversed as BrandLogo } ),
							...( 'newspack_logo_alt' in changes && { _logo_alt: changes.newspack_logo_alt as BrandLogo } ),
							...( 'newspack_logo_alt_reversed' in changes && {
								_logo_alt_reversed: changes.newspack_logo_alt_reversed as BrandLogo,
							} ),
						} )
					}
					tileColors={ {
						light: light.find( ( { slug } ) => slug === 'base' )?.color,
						dark: hasDarkMode ? darkPicks.base ?? dark?.base : undefined,
					} }
				/>
			</SplitSection.Content>
		</SplitSection.Root>
	);
}

/**
 * A row of colors the brand can change.
 *
 * @param props          Props.
 * @param props.label    Heading.
 * @param props.colors   The colors.
 * @param props.picks    The colors the brand changed, keyed by slug.
 * @param props.onChange Sets a color; an empty value resets it.
 * @param props.onReset  Resets every color.
 */
function BrandPalette( {
	label,
	colors,
	picks,
	onChange,
	onReset,
}: {
	label: string;
	colors: Array< { slug: string; name: string; color: string } >;
	picks: Picks;
	onChange: ( slug: string, color: string ) => void;
	onReset: () => void;
} ) {
	const id = useInstanceId( BrandPalette, 'newspack-brand-palette' );
	return (
		<Stack direction="column" gap="sm">
			<Stack direction="row" gap="sm" align="center" justify="space-between">
				<Text
					variant="heading-sm"
					render={
						<h3 id={ id } className="newspack-brand__palette-label">
							{ label }
						</h3>
					}
				/>
				<Button
					size="small"
					icon={ resetIcon }
					onClick={ onReset }
					disabled={ ! Object.keys( picks ).length }
					accessibleWhenDisabled
					/* translators: %s: palette name, e.g. "Theme (Dark)". */
					label={ sprintf( __( 'Reset all colors in %s', 'newspack-plugin' ), label ) }
				/>
			</Stack>
			<div role="group" className="newspack-brand__colors" aria-labelledby={ id }>
				{ colors.map( ( { slug, name, color } ) => (
					<BrandColorSwatch
						key={ slug }
						name={ name }
						color={ color }
						isChanged={ Boolean( picks[ slug ] ) }
						onChange={ ( value: string ) => onChange( slug, value ) }
					/>
				) ) }
			</div>
		</Stack>
	);
}

/**
 * Brand colors on block themes. Only colors that differ from the starting palette are saved.
 *
 * @param props            Props.
 * @param props.brand      Brand.
 * @param props.palettes   The brand's palettes.
 * @param props.updateMeta Updates the brand meta.
 */
export function BlockThemeColors( { brand, palettes, updateMeta }: Pick< SectionProps, 'brand' | 'updateMeta' > & { palettes: BrandPalettes } ) {
	if ( ! blockThemeData ) {
		return null;
	}
	const { colorPrefix, palettes: variations } = blockThemeData;
	const { light, dark, darkPicks, hasDarkMode, hasError } = palettes;
	const picks = getLightPicks( brand, colorPrefix );

	const saveLight = ( next: Picks ) =>
		updateMeta( {
			_theme_colors: [
				...( brand.meta._theme_colors || [] ).filter( ( { name } ) => ! name.startsWith( colorPrefix ) ),
				...Object.entries( next ).map( ( [ slug, color ] ) => ( { name: colorPrefix + slug, color } ) ),
			],
		} );
	const saveDark = ( next: Picks ) => updateMeta( { _block_theme_dark_palette: next } );

	return (
		<Stack direction="column" gap="xl">
			{ variations.length > 0 && (
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Start from', 'newspack-plugin' ) }
					help={ __( 'The main site’s colors, or one of the theme’s style variations.', 'newspack-plugin' ) }
					value={ brand.meta._block_theme_palette || '' }
					options={ [
						{ label: __( 'Main site colors', 'newspack-plugin' ), value: '' },
						...variations.map( ( { title } ) => ( { label: title, value: title } ) ),
					] }
					onChange={ ( _block_theme_palette: string ) => updateMeta( { _block_theme_palette } ) }
				/>
			) }
			{ light.length > 0 ? (
				<BrandPalette
					label={ hasDarkMode ? __( 'Theme (Light)', 'newspack-plugin' ) : __( 'Theme', 'newspack-plugin' ) }
					colors={ light }
					picks={ picks }
					onChange={ ( slug, color ) => saveLight( withPick( picks, slug, color, light.find( item => item.slug === slug )?.start ) ) }
					onReset={ () => saveLight( {} ) }
				/>
			) : (
				<Text variant="body-md" render={ <p /> }>
					{ __( 'The active theme has no palette colors.', 'newspack-plugin' ) }
				</Text>
			) }
			{ hasDarkMode && hasError && (
				<Notice status="warning" isDismissible={ false }>
					{ __( 'The dark colors could not be updated. Reload the page to try again.', 'newspack-plugin' ) }
				</Notice>
			) }
			{ hasDarkMode && dark && (
				<BrandPalette
					label={ __( 'Theme (Dark)', 'newspack-plugin' ) }
					colors={ light.map( ( { slug, name, color } ) => ( { slug, name, color: darkPicks[ slug ] ?? dark[ slug ] ?? color } ) ) }
					picks={ darkPicks }
					onChange={ ( slug, color ) =>
						// The palette is worked out on the base the brand picked, so it has no other base to compare with.
						saveDark( withPick( darkPicks, slug, color, slug === 'base' && darkPicks.base ? undefined : dark[ slug ] ) )
					}
					onReset={ () => saveDark( {} ) }
				/>
			) }
		</Stack>
	);
}

/**
 * Menus on a brand's pages.
 *
 * @param props                Props.
 * @param props.brand          Brand.
 * @param props.brands         All saved brands.
 * @param props.updateMeta     Updates the brand meta.
 * @param props.wizardApiFetch API fetch.
 */
export function BlockThemeMenus( { brand, brands, updateMeta, wizardApiFetch }: SectionProps ) {
	const [ menus, setMenus ] = useState< BlockThemeMenu[] >( [ ...( blockThemeData?.menus || [] ) ] );
	const [ message, setMessage ] = useState( '' );
	if ( ! blockThemeData ) {
		return null;
	}
	const title = ( id: number ) =>
		menus.find( menu => menu.value === id )?.label || sprintf( /* translators: %d: menu ID. */ __( 'Menu %d', 'newspack-plugin' ), id );
	const editUrl = ( id: number ) => menus.find( menu => menu.value === id )?.editUrl;
	const choices = menuChoices( brand );

	// Menus in main parts the brand uses: picked here. Menus in its own parts: edited in the part.
	const shared = new Map< number, string[] >();
	const own: Array< { part: BlockThemePart; slot: BlockThemeSlot } > = [];
	blockThemeData.slots.forEach( slot => {
		const slug = ownPart( brand, slot );
		const part = blockThemeData.parts[ slug || slot.main ];
		if ( ! part?.navs.length ) {
			return;
		}
		if ( slug ) {
			own.push( { part, slot } );
			return;
		}
		part.navs.forEach( nav => {
			const where = nav.fallback
				? /* translators: %s: template part title. */ sprintf(
						__( '%s: no menu selected, so it shows the newest menu', 'newspack-plugin' ),
						part.title
				  )
				: part.title;
			shared.set( nav.id, [ ...( shared.get( nav.id ) || [] ), where ] );
		} );
	} );

	const setChoice = ( source: number, menu: number ) => {
		const next = { ...choices };
		delete next[ source ];
		if ( menu && menu !== source ) {
			next[ source ] = menu;
		}
		updateMeta( { _block_theme_menus: next } );
	};

	const copy = ( source: number, empty: boolean ) => {
		setMessage( '' );
		wizardApiFetch(
			{
				path: `/newspack-multibranded-site/v1/brands/${ brand.id }/copy-menu`,
				method: 'POST',
				data: { source, empty },
			},
			{
				onSuccess( menu: BlockThemeMenu ) {
					blockThemeData.menus.push( menu );
					setMenus( current => [ ...current, menu ] );
					setChoice( source, menu.value );
					setMessage(
						sprintf(
							/* translators: %s: menu name. */
							__( '“%s” was made and selected. Save the brand to use it, then edit it in the Site Editor.', 'newspack-plugin' ),
							menu.label
						)
					);
				},
			}
		);
	};

	return (
		<SplitSection.Root>
			<SplitSection.Header
				title={ __( 'Menus', 'newspack-plugin' ) }
				description={ __(
					'Brands use the main site’s menus unless you pick another one here. “Copy” (a copy of the main menu) or “Add new” (an empty menu) makes a menu named “… [Brand]” that you can edit in the Site Editor.',
					'newspack-plugin'
				) }
			/>
			<SplitSection.Content>
				{ message && (
					<Notice status="success" isDismissible={ false }>
						{ message }
					</Notice>
				) }
				{ own.map( ( { part, slot } ) => (
					<Text variant="body-md" render={ <p /> } key={ slot.slot }>
						{ createInterpolateElement(
							sprintf(
								/* translators: 1: template part title, 2: list of menu names. */
								_n(
									'“%1$s” is this brand’s own template part and uses %2$s. To change it, <a>edit “%1$s” in the Site Editor</a>.',
									'“%1$s” is this brand’s own template part and uses %2$s. To change these menus, <a>edit “%1$s” in the Site Editor</a>.',
									part.navs.length,
									'newspack-plugin'
								),
								part.title,
								formatList(
									part.navs.map( nav =>
										nav.fallback
											? /* translators: %s: menu name. */ sprintf(
													__( '%s (no menu selected, so it shows the newest menu)', 'newspack-plugin' ),
													title( nav.id )
											  )
											: title( nav.id )
									)
								)
							),
							{ a: <Button variant="link" href={ part.editUrl } /> }
						) }
					</Text>
				) ) }
				{ [ ...shared.entries() ].map( ( [ id, where ] ) => {
					const current = choices[ id ] && menus.some( menu => menu.value === choices[ id ] ) ? choices[ id ] : 0;
					const shown = current || id;
					return (
						<Stack key={ id } direction="column" gap="sm">
							<SelectControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								id={ `newspack-brand-menu-${ id }` }
								label={ title( id ) }
								help={ [ `${ where.join( ', ' ) }.`, menuUsage( shown, brand, brands ) ].filter( Boolean ).join( ' ' ) }
								value={ String( current || id ) }
								onChange={ ( value: string ) => setChoice( id, Number( value ) ) }
							>
								<option value={ id }>
									{ /* translators: %s: menu name. */ sprintf( __( 'Main site: %s', 'newspack-plugin' ), title( id ) ) }
								</option>
								<optgroup label={ __( 'Other menus', 'newspack-plugin' ) }>
									{ menus
										.filter( menu => menu.value !== id )
										.map( menu => (
											<option key={ menu.value } value={ menu.value }>
												{ menu.label }
											</option>
										) ) }
								</optgroup>
							</SelectControl>
							<Stack direction="row" gap="md">
								{ editUrl( shown ) && (
									<Button
										variant="link"
										href={ editUrl( shown ) }
										/* translators: %s: menu name. */
										aria-label={ sprintf( __( 'Edit %s in the Site Editor', 'newspack-plugin' ), title( shown ) ) }
									>
										{ __( 'Edit', 'newspack-plugin' ) }
									</Button>
								) }
								{ ! current && brand.id > 0 && (
									<Fragment>
										<Button variant="link" onClick={ () => copy( id, false ) }>
											{ __( 'Copy', 'newspack-plugin' ) }
										</Button>
										<Button variant="link" onClick={ () => copy( id, true ) }>
											{ __( 'Add new', 'newspack-plugin' ) }
										</Button>
									</Fragment>
								) }
							</Stack>
						</Stack>
					);
				} ) }
				{ shared.size > 0 && ! brand.id && (
					<Text variant="body-md" render={ <p /> }>
						{ __( 'Save the brand to make menus for it.', 'newspack-plugin' ) }
					</Text>
				) }
				{ ! shared.size && ! own.length && (
					<Text variant="body-md" render={ <p /> }>
						{ __( 'This brand’s header, footer and sidebar have no menus.', 'newspack-plugin' ) }
					</Text>
				) }
			</SplitSection.Content>
		</SplitSection.Root>
	);
}

/**
 * Header, footer and sidebar parts on a brand's pages.
 *
 * @param props                Props.
 * @param props.brand          Brand.
 * @param props.brands         All saved brands.
 * @param props.updateMeta     Updates the brand meta.
 * @param props.wizardApiFetch API fetch.
 */
export function BlockThemeParts( { brand, brands, updateMeta, wizardApiFetch }: SectionProps ) {
	const [ parts, setParts ] = useState< Record< string, BlockThemePart > >( blockThemeData?.parts || {} );
	const [ message, setMessage ] = useState( '' );
	const [ pendingReplace, setPendingReplace ] = useState< { slot: BlockThemeSlot; copy: BlockThemePart } | null >( null );
	const { confirmDialog, requestConfirm } = useConfirmDialog( {
		title: __( 'Replace the copy?', 'newspack-plugin' ),
		message: pendingReplace
			? sprintf(
					/* translators: 1: copy's title, 2: main template part title. */
					__( 'Replace “%1$s” with a fresh copy of “%2$s”? Changes made to it will be lost.', 'newspack-plugin' ),
					pendingReplace.copy.title,
					parts[ pendingReplace.slot.main ]?.title || pendingReplace.slot.main
			  ) +
			  ' ' +
			  partUsage( pendingReplace.copy.slug, brand, brands )
			: '',
		confirmButtonText: __( 'Replace', 'newspack-plugin' ),
		isDestructive: true,
	} );
	if ( ! blockThemeData ) {
		return null;
	}
	const choices = partChoices( brand );

	const setChoice = ( slot: BlockThemeSlot, slug: string ) => {
		const next = { ...choices };
		delete next[ slot.slot ];
		if ( slug && slug !== slot.main ) {
			next[ slot.slot ] = slug;
		}
		updateMeta( { _block_theme_parts: next } );
	};

	const earlierCopy = ( slot: BlockThemeSlot ) =>
		Object.values( parts ).find( part => part.slug !== slot.main && part.copyOf === `${ brand.id }:${ slot.slot }` );

	const copy = ( slot: BlockThemeSlot, replace = '' ) => {
		setMessage( '' );
		wizardApiFetch(
			{
				path: `/newspack-multibranded-site/v1/brands/${ brand.id }/copy-part`,
				method: 'POST',
				data: { slot: slot.slot, replace },
			},
			{
				onSuccess( part: BlockThemePart ) {
					blockThemeData.parts[ part.slug ] = part;
					setParts( current => ( { ...current, [ part.slug ]: part } ) );
					setChoice( slot, part.slug );
					setMessage(
						replace
							? /* translators: %s: template part title. */ sprintf(
									__( '“%s” was replaced with a fresh copy and selected. Save the brand to use it.', 'newspack-plugin' ),
									part.title
							  )
							: /* translators: %s: template part title. */ sprintf(
									__( '“%s” was made and selected. Save the brand to use it, then edit it in the Site Editor.', 'newspack-plugin' ),
									part.title
							  )
					);
				},
			}
		);
	};

	const owned: string[] = [];
	blockThemeData.slots.forEach( slot => {
		const slug = ownPart( brand, slot );
		if ( slug ) {
			/* translators: 1: slot name, e.g. "Desktop header", 2: template part title. */
			owned.push( sprintf( __( '%1$s (%2$s)', 'newspack-plugin' ), slot.label, parts[ slug ]?.title || slug ) );
		}
	} );
	let status: string = __( 'Uses the main site’s header, footer and sidebar.', 'newspack-plugin' );
	if ( owned.length === blockThemeData.slots.length ) {
		/* translators: %s: list of template parts. */
		status = sprintf( __( 'This brand’s own parts: %s.', 'newspack-plugin' ), formatList( owned ) );
	} else if ( owned.length ) {
		/* translators: %s: list of template parts. */
		status = sprintf( __( 'This brand’s own parts: %s. Everything else uses the main site’s parts.', 'newspack-plugin' ), formatList( owned ) );
	}

	return (
		<Fragment>
			<SplitSection.Root>
				<SplitSection.Header
					title={ __( 'Header, footer and sidebar', 'newspack-plugin' ) }
					description={ __(
						'Leave these on the main header, footer and sidebar unless this brand needs a different layout. “Copy” makes a template part named “… [Brand]” that you can edit in the Site Editor. A copy is separate from the main one: later changes to the main part don’t appear in it.',
						'newspack-plugin'
					) }
				/>
				<SplitSection.Content>
					<Text variant="body-md" render={ <p /> }>
						{ status }
					</Text>
					{ message && (
						<Notice status="success" isDismissible={ false }>
							{ message }
						</Notice>
					) }
					{ ! brand.id && (
						<Text variant="body-md" render={ <p /> }>
							{ __( 'Save the brand to make copies for it.', 'newspack-plugin' ) }
						</Text>
					) }
					{ blockThemeData.slots.map( slot => {
						const current = ownPart( brand, slot );
						const shown = current || slot.main;
						const mainTitle = parts[ slot.main ]?.title || slot.main;
						const saved = choices[ slot.slot ];
						const earlier = current ? null : earlierCopy( slot );
						const help = [ partUsage( shown, brand, brands ) ];
						if ( saved && saved !== slot.main && ! current ) {
							help.push(
								sprintf(
									/* translators: %s: template part slug. */
									__(
										'The chosen part (%s) isn’t available in the current theme, so this brand shows the main one.',
										'newspack-plugin'
									),
									saved
								)
							);
						}
						return (
							<Stack key={ slot.slot } direction="column" gap="sm">
								<SelectControl
									__next40pxDefaultSize
									__nextHasNoMarginBottom
									id={ `newspack-brand-part-${ slot.slot }` }
									label={ slot.label }
									help={ help.filter( Boolean ).join( ' ' ) }
									value={ current }
									onChange={ ( value: string ) => setChoice( slot, value ) }
								>
									<option value="">
										{ /* translators: %s: template part title. */ sprintf( __( 'Main site: %s', 'newspack-plugin' ), mainTitle ) }
									</option>
									<optgroup label={ __( 'Other template parts', 'newspack-plugin' ) }>
										{ Object.values( parts )
											.filter( part => part.area === slot.area && part.slug !== slot.main )
											.map( part => (
												<option key={ part.slug } value={ part.slug }>
													{ part.title }
												</option>
											) ) }
									</optgroup>
								</SelectControl>
								<Stack direction="row" gap="md">
									{ parts[ shown ] && (
										<Button
											variant="link"
											href={ parts[ shown ].editUrl }
											/* translators: %s: template part title. */
											aria-label={ sprintf( __( 'Edit %s in the Site Editor', 'newspack-plugin' ), parts[ shown ].title ) }
										>
											{ __( 'Edit', 'newspack-plugin' ) }
										</Button>
									) }
									{ brand.id > 0 && ! current && ! earlier && (
										<Button variant="link" onClick={ () => copy( slot ) }>
											{ __( 'Copy', 'newspack-plugin' ) }
										</Button>
									) }
								</Stack>
								{ brand.id > 0 && earlier && (
									<Text variant="body-md" render={ <p /> }>
										{
											/* translators: %s: template part title. */
											sprintf( __( 'This brand already has a copy, “%s”:', 'newspack-plugin' ), earlier.title )
										}{ ' ' }
										<Button variant="link" onClick={ () => setChoice( slot, earlier.slug ) }>
											{ __( 'Use it again', 'newspack-plugin' ) }
										</Button>{ ' ' }
										<Button
											variant="link"
											isDestructive
											onClick={ () => {
												setPendingReplace( { slot, copy: earlier } );
												requestConfirm( () => copy( slot, earlier.slug ) );
											} }
										>
											{ __( 'Replace it with a fresh copy', 'newspack-plugin' ) }
										</Button>
									</Text>
								) }
							</Stack>
						);
					} ) }
				</SplitSection.Content>
			</SplitSection.Root>
			{ confirmDialog }
		</Fragment>
	);
}
