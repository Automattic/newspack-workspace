/**
 * Newspack > Settings > Theme and Brand
 */

/**
 * External dependencies.
 */
import type { ReactNode } from 'react';

/**
 * WordPress dependencies.
 */
import { __ } from '@wordpress/i18n';
import { useState, useEffect, useRef, Fragment } from '@wordpress/element';
import { useDispatch } from '@wordpress/data';
import { Notice } from '@wordpress/components';

/**
 * Internal dependencies.
 */
import ThemeSelection from './theme-select';
import WizardsTab from '../../../../wizards-tab';
import WizardSection from '../../../../wizards-section';
import { HomepageSelect } from './homepage-select';
import { CollapsibleGroup, Divider, SplitSection, useUnsavedChangesDialog } from '../../../../../../packages/components/src';
import { WIZARD_STORE_NAMESPACE } from '../../../../../../packages/components/src/wizard/store';
import { useWizardApiFetch } from '../../../../hooks/use-wizard-api-fetch';
import { useErrorNoticeFocus } from '../../../../hooks/use-error-notice-focus';
import Header from './header';
import Footer from './footer';
import Colors from './colors';
import Logos from './logos';
import Typography from './typography';
import { DEFAULT_THEME_MODS } from '../constants';
import { footerColor } from './utils';

const DEFAULT_DATA: ThemeData = {
	etc: { post_count: '0' },
	theme: 'newspack-theme',
	homepage_patterns: [],
	theme_mods: { ...DEFAULT_THEME_MODS },
};

type SetupActionEvent = { currentTarget: Element | null };

type SetupFooterActions = {
	finish: ( event?: SetupActionEvent ) => void;
	skip: ( event?: SetupActionEvent ) => void;
	preview: ( event?: SetupActionEvent ) => Promise< void >;
	isBusy: boolean;
	isFinishing: boolean;
	isPreviewing: boolean;
};

type ThemeBrandProps = {
	isPartOfSetup?: boolean;
	renderSetupFooter?: ( actions: SetupFooterActions ) => ReactNode;
	renderSetupSection?: ( section: ReactNode ) => ReactNode;
	onSetupComplete?: () => void;
};

const ThemeBrand = ( { isPartOfSetup = false, renderSetupFooter, renderSetupSection, onSetupComplete }: ThemeBrandProps ) => {
	const { wizardApiFetch, isFetching, errorMessage, resetError } = useWizardApiFetch( 'newspack-settings/theme-mods' );
	const { setHeaderData, addNotice, removeNotice } = useDispatch( WIZARD_STORE_NAMESPACE );
	const [ data, setDataState ] = useState< ThemeData >( DEFAULT_DATA );
	const [ savedData, setSavedData ] = useState< ThemeData >( DEFAULT_DATA );

	const [ completing, setCompleting ] = useState< 'finish' | 'skip' | null >( null );
	const [ isPreviewing, setIsPreviewing ] = useState( false );
	const isMounted = useRef( true );
	useEffect(
		() => () => {
			isMounted.current = false;
		},
		[]
	);

	const {
		wrapperProps: noticeWrapperProps,
		registerSubmit,
		spokenMessage,
	} = useErrorNoticeFocus( errorMessage, __( 'Theme and Brand error', 'newspack-plugin' ) );

	function setData( newData: ThemeData ) {
		setDataState( { ...data, ...newData } );
	}

	function setFetchedData( res: ThemeData ) {
		setData( res );
		setSavedData( { ...data, ...res } );
	}

	const completeSetup = () =>
		wizardApiFetch( {
			path: '/newspack/v1/wizard/newspack-setup-wizard/complete',
			method: 'POST',
		} ).then( () => {
			if ( isMounted.current ) {
				onSetupComplete?.();
			}
		} );

	const runSetupAction = async ( withSave: boolean, event?: SetupActionEvent ) => {
		registerSubmit( event );
		setCompleting( withSave ? 'finish' : 'skip' );
		try {
			if ( withSave ) {
				await save();
			} else {
				resetError();
			}
			await completeSetup();
		} catch {
			setCompleting( null );
		}
	};

	const previewSite = async ( event?: SetupActionEvent ) => {
		registerSubmit( event );
		setIsPreviewing( true );
		try {
			await save();
		} finally {
			if ( isMounted.current ) {
				setIsPreviewing( false );
			}
		}
	};

	async function save() {
		resetError();
		const requestData = data;
		const { theme_mods: themeMods } = requestData;
		const payload =
			themeMods.footer_color === 'custom' && ! themeMods.footer_color_hex
				? { ...requestData, theme_mods: { ...themeMods, footer_color_hex: footerColor( themeMods ) } }
				: requestData;
		return new Promise( ( resolve, reject ) =>
			wizardApiFetch< Partial< ThemeData > >(
				{
					data: payload,
					path: '/newspack/v1/wizard/newspack-setup-wizard/theme',
					method: 'POST',
					updateCacheMethods: [ 'GET' ],
				},
				{
					onSuccess: res => {
						const saved = { ...payload, ...res };
						setSavedData( saved );
						// Controls stay editable mid-request; keep any edit made meanwhile, unsaved.
						setDataState( current => {
							if ( current === requestData ) {
								return saved;
							}
							// Carry over a footer color the save filled in, or undoing that edit would still read as unsaved.
							const filledHex = payload !== requestData && saved.theme_mods?.footer_color_hex;
							return filledHex && current.theme_mods.footer_color === 'custom' && ! current.theme_mods.footer_color_hex
								? { ...current, theme_mods: { ...current.theme_mods, footer_color_hex: filledHex } }
								: current;
						} );
						if ( ! isPartOfSetup ) {
							removeNotice( 'theme-and-brand-saved' );
							addNotice( {
								id: 'theme-and-brand-saved',
								type: 'success',
								message: __( 'Settings saved.', 'newspack-plugin' ),
							} );
						}
						resolve( res );
					},
				}
			).catch( reject )
		);
	}

	useEffect( () => {
		wizardApiFetch(
			{
				path: '/newspack/v1/wizard/newspack-setup-wizard/theme',
			},
			{
				onSuccess: setFetchedData,
			}
		).catch( () => {} );
	}, [] );

	// The header keeps whichever callback it was handed, so publishing `save`
	// directly would pin the state of the render that published it.
	const submit = useRef( save );
	submit.current = save;

	const isDirty = data.theme !== savedData.theme || JSON.stringify( data.theme_mods ) !== JSON.stringify( savedData.theme_mods );

	useEffect( () => {
		if ( isPartOfSetup ) {
			return;
		}
		setHeaderData( {
			actions: [
				{
					type: 'primary',
					label: __( 'Save', 'newspack-plugin' ),
					action: () => submit.current().catch( () => {} ),
					disabled: isFetching || ! isDirty,
				},
				{
					type: 'more',
					label: __( 'Open Customizer', 'newspack-plugin' ),
					href: `customize.php?return=${ encodeURIComponent( window.location.href ) }`,
				},
			],
		} );
	}, [ isPartOfSetup, isFetching, isDirty, setHeaderData ] );

	const { confirmDialog: navBlockDialog } = useUnsavedChangesDialog( {
		when: isDirty && ! isFetching && ! completing,
	} );

	const updateThemeMods = ( theme_mods: Partial< ThemeMods > ) => setData( { ...data, theme_mods: { ...data.theme_mods, ...theme_mods } } );

	const sections = [
		{
			key: 'logos',
			title: __( 'Logos', 'newspack-plugin' ),
			description: __( 'Upload your site logo and an optional alternative for the footer.', 'newspack-plugin' ),
			content: <Logos themeMods={ data.theme_mods } onUpdate={ updateThemeMods } />,
		},
		{
			key: 'colors',
			title: __( 'Colors', 'newspack-plugin' ),
			description: __( 'Pick your primary and secondary colors.', 'newspack-plugin' ),
			content: <Colors themeMods={ data.theme_mods } updateColors={ updateThemeMods } />,
		},
		{
			key: 'typography',
			title: __( 'Typography', 'newspack-plugin' ),
			description: __( 'Define the font pairing to use throughout your site.', 'newspack-plugin' ),
			content: <Typography data={ data.theme_mods } update={ updateThemeMods } />,
		},
		{
			key: 'header',
			title: __( 'Header', 'newspack-plugin' ),
			description: __( 'Set the header layout and background.', 'newspack-plugin' ),
			content: <Header themeMods={ data.theme_mods } updateHeader={ updateThemeMods } />,
		},
		{
			key: 'footer',
			title: __( 'Footer', 'newspack-plugin' ),
			description: __( 'Personalize the footer of your site.', 'newspack-plugin' ),
			content: <Footer themeMods={ data.theme_mods } onUpdate={ updateThemeMods } />,
		},
	];

	const inSetupColumn = ( section: ReactNode ) => ( renderSetupSection ? renderSetupSection( section ) : section );

	const notice = errorMessage && (
		<div { ...noticeWrapperProps }>
			<Notice status="error" isDismissible={ false } politeness="polite" spokenMessage={ spokenMessage }>
				{ errorMessage }
			</Notice>
		</div>
	);

	return (
		<WizardsTab isFetching={ isFetching } className={ isPartOfSetup ? 'setup-design' : '' }>
			{ navBlockDialog }
			{ ! isPartOfSetup && notice }
			{ ! isPartOfSetup && (
				<WizardSection title={ __( 'Theme', 'newspack-plugin' ) } description={ __( 'Update your site’s theme.', 'newspack-plugin' ) }>
					<ThemeSelection
						theme={ isFetching ? '' : data.theme || 'newspack-theme' }
						updateTheme={ theme => setData( { ...data, theme } ) }
					/>
				</WizardSection>
			) }
			{ isPartOfSetup &&
				inSetupColumn(
					<>
						{ notice }
						<CollapsibleGroup titleLevel={ 3 } titleSize="xl">
							<CollapsibleGroup.Item
								title={ __( 'Homepage', 'newspack-plugin' ) }
								description={ __( 'Select a homepage layout.', 'newspack-plugin' ) }
								defaultOpen
							>
								<HomepageSelect
									columns={ 3 }
									isFetching={ isFetching }
									homepagePatternIndex={ data.theme_mods.homepage_pattern_index }
									homepagePatterns={ data.homepage_patterns }
									updateHomepagePattern={ homepage_pattern_index => {
										setData( {
											...data,
											theme_mods: {
												...data.theme_mods,
												homepage_pattern_index,
											},
										} );
									} }
								/>
							</CollapsibleGroup.Item>
							{ sections.map( ( { key, title, description, content } ) => (
								<CollapsibleGroup.Item key={ key } title={ title } description={ description }>
									{ content }
								</CollapsibleGroup.Item>
							) ) }
						</CollapsibleGroup>
					</>
				) }
			{ ! isPartOfSetup &&
				sections.map( ( { key, title, description, content } ) => (
					<Fragment key={ key }>
						<Divider alignment="full-width" variant="tertiary" />
						<SplitSection.Root>
							<SplitSection.Header title={ title } description={ description } />
							<SplitSection.Content>{ content }</SplitSection.Content>
						</SplitSection.Root>
					</Fragment>
				) ) }
			{ isPartOfSetup &&
				renderSetupFooter?.( {
					finish: ( event?: SetupActionEvent ) => runSetupAction( true, event ),
					skip: ( event?: SetupActionEvent ) => runSetupAction( false, event ),
					preview: previewSite,
					isBusy: isFetching || !! completing || isPreviewing,
					isFinishing: completing === 'finish',
					isPreviewing,
				} ) }
		</WizardsTab>
	);
};

export default ThemeBrand;
