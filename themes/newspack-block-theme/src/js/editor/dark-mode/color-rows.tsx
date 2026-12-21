/**
 * WordPress dependencies
 */
import {
	ContrastChecker,
	InspectorControls,
	store as blockEditorStore,
	// Core's own rows and palettes, which it exports under these names only.
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalColorGradientSettingsDropdown as ColorGradientSettingsDropdown,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalUseMultipleOriginColorsAndGradients as useMultipleOriginColorsAndGradients,
} from '@wordpress/block-editor';
import { Notice } from '@wordpress/components';
import { createHigherOrderComponent } from '@wordpress/compose';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	canUseDarkPalette,
	getLightColors,
	getPresetSlug,
	hasLightOnlyText,
	hasLightOnlyTextGradient,
	isDarkSurfacePin,
	isPinned,
	setDarkColor,
	setLightBackground,
	setLightText,
	updateDarkColors,
	type ColorAttributes,
	type DarkColorKey,
} from './block-colors';
import { getColorRowSupport, type ColorRowSupport } from './block-support';
import { useSiteColorSettings } from './core-controls';
import { store } from './store';

type BlockEditProps = {
	name: string;
	clientId: string;
	attributes: ColorAttributes;
	setAttributes: ( attributes: ColorAttributes ) => void;
	isSelected: boolean;
	[ key: string ]: unknown;
};

type RowsProps = BlockEditProps & { support: ColorRowSupport };

type Palette< Key extends string > = Array< { name: string } & Record< Key, Array< { name: string; slug: string } & Record< string, string > > > >;

type Row = {
	label: string;
	type: 'color' | 'gradient';
	value?: string;
	isShownByDefault: boolean;
	update: ( attributes: ColorAttributes, value?: string ) => ColorAttributes;
};

type ResetContext = { attributes?: ColorAttributes };

/**
 * Core mounts this slot only while a state such as Hover, or a single
 * viewport, is being styled. The Light and Dark rows set the default state, so
 * core's controls come back for as long as it is there.
 */
const StyleStateProbe = ( { clientId }: { clientId: string } ) => {
	const { setCoreControlsClientId } = useDispatch( store );
	useEffect( () => {
		setCoreControlsClientId( clientId );
		return () => {
			setCoreControlsClientId( null );
		};
	}, [ clientId, setCoreControlsClientId ] );
	return null;
};

const ColorRowsNotice = ( {
	className = '',
	onUseDarkPalette,
}: {
	className?: string;
	onUseDarkPalette?: ( event: React.MouseEvent< HTMLElement > ) => void;
} ) => (
	<Notice
		className={ `newspack-dark-rows__notice ${ className }` }
		status="warning"
		isDismissible={ false }
		spokenMessage=""
		actions={ onUseDarkPalette ? [ { label: __( 'Use the dark palette', 'newspack-block-theme' ), onClick: onUseDarkPalette } ] : [] }
	>
		{ __( 'No dark color set. This block keeps its light color on a dark page.', 'newspack-block-theme' ) }
	</Notice>
);

const ColorRows = ( { name, clientId, attributes, setAttributes, support }: RowsProps ) => {
	const allowed = useSiteColorSettings( clientId, name );
	const darkSlugs = useSelect( select => select( store ).getDarkSlugs(), [] );
	const { colors, gradients, disableCustomColors, disableCustomGradients } = useMultipleOriginColorsAndGradients() as {
		colors: Palette< 'colors' >;
		gradients: Palette< 'gradients' >;
		disableCustomColors: boolean;
		disableCustomGradients: boolean;
	};
	const presets = useMemo(
		() => ( {
			color: colors.flatMap( origin => origin.colors ),
			gradient: gradients.flatMap( origin => origin.gradients ),
		} ),
		[ colors, gradients ]
	);

	const needsDarkTextGradient = hasLightOnlyTextGradient( attributes );
	const usesBackgroundGradient = support.backgroundGradient && allowed.backgroundGradient;
	const hasColors = presets.color.length > 0 || ! disableCustomColors;
	const hasGradients = presets.gradient.length > 0 || ! disableCustomGradients;
	const light = getLightColors( attributes );
	const dark = attributes.newspackDark ?? {};

	const toPicker = ( type: Row[ 'type' ], value?: string ) => {
		const slug = getPresetSlug( value, type );
		if ( ! slug ) {
			return value;
		}
		return presets[ type ].find( preset => preset.slug === slug )?.[ type ] ?? `var(--wp--preset--${ type }--${ slug })`;
	};
	const fromPicker = ( type: Row[ 'type' ], value?: string, pickedSlug?: string ) => {
		const slug = value && ( pickedSlug || presets[ type ].find( preset => preset[ type ] === value )?.slug );
		return slug ? `var:preset|${ type }|${ slug }` : value || undefined;
	};

	// A dark row waits in the panel's menu until either color of its pair is set.
	const pair = ( key: DarkColorKey, labels: [ string, string ], update: Row[ 'update' ], hasLightRow = true ): Row[] => {
		const type = key === 'gradient' ? 'gradient' : 'color';
		const rows: Row[] = [
			{
				label: labels[ 1 ],
				type,
				value: dark[ key ],
				isShownByDefault: !! ( light[ key ] || dark[ key ] || ( key === 'gradient' && needsDarkTextGradient ) ),
				update: ( current, value ) => setDarkColor( current, key, value ),
			},
		];
		if ( hasLightRow ) {
			rows.unshift( { label: labels[ 0 ], type, value: light[ key ], isShownByDefault: support.defaults[ key ], update } );
		}
		return rows;
	};

	const colorLabels: [ string, string ] = [ __( 'Color (Light)', 'newspack-block-theme' ), __( 'Color (Dark)', 'newspack-block-theme' ) ];
	const textRows = support.text && allowed.text && hasColors ? pair( 'text', colorLabels, setLightText ) : [];
	const backgroundRows: Row[] = [];
	if ( support.background && allowed.background && hasColors ) {
		backgroundRows.push(
			...pair( 'background', colorLabels, ( current, background ) => setLightBackground( current, { background }, usesBackgroundGradient ) )
		);
	}
	if ( support.gradient && ( usesBackgroundGradient || allowed.background ) && hasGradients ) {
		backgroundRows.push(
			...pair(
				'gradient',
				[ __( 'Gradient (Light)', 'newspack-block-theme' ), __( 'Gradient (Dark)', 'newspack-block-theme' ) ],
				( current, gradient ) => setLightBackground( current, { gradient }, usesBackgroundGradient ),
				! support.textGradient
			)
		);
	}

	const renderRows = ( rows: Row[] ) => (
		<ColorGradientSettingsDropdown
			__experimentalIsRenderedInSidebar
			panelId={ clientId }
			colors={ colors }
			gradients={ gradients }
			disableCustomColors={ disableCustomColors }
			disableCustomGradients={ disableCustomGradients }
			enableAlpha
			settings={ rows.map( ( { label, type, value, isShownByDefault, update } ) => {
				const onChange = ( picked?: string, slug?: string ) => setAttributes( update( attributes, fromPicker( type, picked, slug ) ) );
				const slug = getPresetSlug( value, type );
				return {
					label,
					isShownByDefault,
					clearable: true,
					// "Reset all" passes only what earlier resets returned, and can
					// cover several blocks, so each block's own attributes are read
					// from the second argument.
					resetAllFilter: ( reset: ColorAttributes, context?: ResetContext ) => ( {
						...reset,
						...update( { ...( context?.attributes ?? attributes ), ...reset } ),
					} ),
					...( type === 'color'
						? { colorValue: toPicker( type, value ), colorSlug: slug, onColorChange: onChange }
						: { gradientValue: toPicker( type, value ), gradientSlug: slug, onGradientChange: onChange } ),
				};
			} ) }
		/>
	);

	const contrast = ( key: 'light' | 'dark', text?: string, background?: string, gradient?: string ) =>
		support.contrast &&
		text &&
		background &&
		! gradient && (
			<div className="newspack-dark-rows__contrast" key={ key }>
				<ContrastChecker textColor={ toPicker( 'color', text ) } backgroundColor={ toPicker( 'color', background ) } enableAlphaChecker />
			</div>
		);

	return (
		<>
			{ textRows.length > 0 && (
				<InspectorControls group="typography">
					{ hasLightOnlyText( attributes ) && <ColorRowsNotice /> }
					{ renderRows( textRows ) }
				</InspectorControls>
			) }
			{ backgroundRows.length > 0 && (
				<InspectorControls group="background">
					{ ( ( isPinned( name, attributes, darkSlugs ) && ! isDarkSurfacePin( name, attributes, darkSlugs ) ) ||
						needsDarkTextGradient ) && (
						<ColorRowsNotice
							className="is-first"
							onUseDarkPalette={
								canUseDarkPalette( name, attributes, darkSlugs )
									? ( { currentTarget } ) => {
											// The notice goes away with its button, so focus goes to the first row after it.
											currentTarget
												.closest( '.components-tools-panel' )
												?.querySelector< HTMLElement >( '.block-editor-panel-color-gradient-settings__dropdown' )
												?.focus();
											setAttributes( { newspackDark: updateDarkColors( dark, { keepLight: false } ) } );
									  }
									: undefined
							}
						/>
					) }
					{ renderRows( backgroundRows ) }
					{ contrast( 'light', light.text, light.background, light.gradient ) }
					{ contrast( 'dark', dark.text, dark.background, dark.gradient ) }
				</InspectorControls>
			) }
		</>
	);
};

const SelectedBlockRows = ( props: RowsProps ) => {
	const { clientId } = props;
	const { isActive, showsCoreControls } = useSelect(
		select => ( {
			isActive: select( store ).isActive(),
			showsCoreControls: select( store ).getCoreControlsClientId() === clientId,
		} ),
		[ clientId ]
	);
	if ( ! isActive ) {
		return null;
	}
	return (
		<>
			<InspectorControls group="style-state">
				<StyleStateProbe clientId={ clientId } />
			</InspectorControls>
			{ ! showsCoreControls && <ColorRows { ...props } /> }
		</>
	);
};

const MaybeRows = ( props: RowsProps ) => {
	const { clientId, isSelected } = props;
	const isFirstOfSelection = useSelect(
		select =>
			( select( blockEditorStore ) as unknown as { isFirstMultiSelectedBlock: ( id: string ) => boolean } ).isFirstMultiSelectedBlock(
				clientId
			),
		[ clientId ]
	);
	return isSelected || isFirstOfSelection ? <SelectedBlockRows { ...props } /> : null;
};

export const addColorRows = () =>
	addFilter(
		'editor.BlockEdit',
		'newspack-block-theme/dark-mode-color-rows',
		createHigherOrderComponent(
			( BlockEdit: React.ComponentType< BlockEditProps > ) => ( props: BlockEditProps ) => {
				const support = getColorRowSupport( props.name );
				return (
					<>
						<BlockEdit { ...props } />
						{ support && <MaybeRows { ...props } support={ support } /> }
					</>
				);
			},
			'withDarkColorRows'
		)
	);
