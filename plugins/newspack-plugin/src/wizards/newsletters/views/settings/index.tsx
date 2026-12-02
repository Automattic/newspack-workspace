/* global newspack_newsletters_wizard */
/**
 * External dependencies
 */
import values from 'lodash/values';
import mapValues from 'lodash/mapValues';
import property from 'lodash/property';
import isEmpty from 'lodash/isEmpty';
import omitBy from 'lodash/omitBy';
import once from 'lodash/once';

/**
 * WordPress dependencies
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { useDispatch } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';
import { sprintf, __ } from '@wordpress/i18n';
import {
	Disabled,
	ExternalLink,
	Notice as WpNotice,
	TextareaControl,
	ToggleControl,
	__experimentalHStack as HStack, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack, // eslint-disable-line @wordpress/no-unsafe-wp-apis
} from '@wordpress/components';
import { Stack, Text } from '@wordpress/ui';

// Wizard-bridge event contract. The newsletters bridge bundle exposes its
// event names on `window.newspackNewslettersEvents`; we fall back to the
// hand-rolled mirror so this file works in isolation (tests, partial loads)
// and so the two repos stay in sync without coordinated edits once the
// bridge ships the global.
const NN_EVENT_NAMESPACE = 'newspack-newsletters';
const NN_FALLBACK_EVENTS: NewslettersBridgeEvents = {
	BRIDGE_MOUNTED: `${ NN_EVENT_NAMESPACE }:bridge-mounted`,
	OPEN_MODAL: `${ NN_EVENT_NAMESPACE }:open-local-list-modal`,
	OPEN_CONFIRM_DELETE: `${ NN_EVENT_NAMESPACE }:open-local-list-confirm-delete`,
	LOCAL_LIST_SAVED: `${ NN_EVENT_NAMESPACE }:local-list-saved`,
	LOCAL_LIST_DELETED: `${ NN_EVENT_NAMESPACE }:local-list-deleted`,
	OPEN_SECTION_MODAL: `${ NN_EVENT_NAMESPACE }:open-section-modal`,
	OPEN_SECTION_CONFIRM_DELETE: `${ NN_EVENT_NAMESPACE }:open-section-confirm-delete`,
	SECTION_SAVED: `${ NN_EVENT_NAMESPACE }:section-saved`,
	SECTION_DELETED: `${ NN_EVENT_NAMESPACE }:section-deleted`,
};
const getNNEvents = (): NewslettersBridgeEvents => ( typeof window !== 'undefined' && window.newspackNewslettersEvents ) || NN_FALLBACK_EVENTS;
const NN_FALLBACK_TIMEOUT_MS = 500;

// Read the bridge-readiness flag synchronously rather than relying on a
// one-shot `BRIDGE_MOUNTED` event. The bridge sets the flag before
// dispatching, so listeners that register late still observe a ready
// bridge — avoiding a spurious fallback redirect.
const isBridgeReady = () => typeof window !== 'undefined' && window.newspackNewslettersBridgeReady === true;

/**
 * Internal dependencies
 */
import {
	Button,
	Card,
	CardListRow,
	CardSettingsGroup,
	CardSortableList,
	Divider,
	Grid,
	IntegrationIcon,
	PluginInstaller,
	SelectControl,
	SplitSection,
	TextControl,
	Waiting,
	espProviderOrder,
	hooks,
	useUnsavedChangesDialog,
} from '../../../../../packages/components/src';
import type { ObjectStateUpdate } from '../../../../../packages/components/src/hooks/useObjectState';
import { WIZARD_STORE_NAMESPACE } from '../../../../../packages/components/src/wizard/store';
import type {
	NewslettersBridgeEvents,
	NewslettersConfigValues,
	NewslettersError,
	NewslettersLabels,
	NewslettersSetting,
	NewslettersSettingValue,
	NewslettersWizardData,
	ListSection,
	SubscriptionList,
} from '../../types';
import Tracking from './tracking';
import MyAccountFields from './my-account-fields';

import './style.scss';

const LETTERHEAD_KEY = 'newspack_newsletters_letterhead_api_key';
const MY_ACCOUNT_GROUP = 'my_account';
const isMyAccountSetting = ( setting?: { group?: string } ) => setting?.group === MY_ACCOUNT_GROUP;
// With Audience Management on, the Audience wizard's My Account tab edits these settings, so this screen neither shows nor saves them.
const isMyAccountTabEnabled = () =>
	typeof newspack_newsletters_wizard !== 'undefined' && Boolean( newspack_newsletters_wizard.is_audience_management_enabled );

// Signature over a provider's settings (keys sourced from the settings
// metadata), so any credential change — key, URL, secret — is detected.
const providerSettingsSignature = (
	config: NewslettersConfigValues | null | undefined,
	settings: Record< string, NewslettersSetting > | undefined,
	provider?: string
) =>
	Object.values( settings || {} )
		.filter( setting => setting?.provider && setting.provider === provider )
		.map( setting => setting.key )
		.sort()
		.map( key => config?.[ key ] ?? '' )
		.join( '|' );

type SettingsProps = {
	/** Called with the flat key → value config whenever the fetched settings change. */
	onUpdate?: ( config: NewslettersConfigValues ) => void;
	/** Called with the `configured` flag from the settings endpoint. */
	onConfigured?: ( configured: boolean ) => void;
	/** Called with the provider-specific labels from the settings endpoint. */
	onLabels?: ( labels: NewslettersLabels ) => void;
	/** Called with the Letterhead API key setting's metadata, when present. */
	onLetterheadSetting?: ( setting: NewslettersSetting ) => void;
	/** Called with the settings for the reader's Newsletters page in My Account, when this screen edits them. */
	onMyAccountSettings?: ( settings: NewslettersSetting[] ) => void;
	/** The current flat key → value config, sent on save. */
	newslettersConfig?: NewslettersConfigValues;
	/** The provider persisted by the last save. */
	savedProvider?: string;
	/** Whether the ESP is connected. */
	espConnected?: boolean;
	/** Called with the `esp_connected` flag from the settings endpoint. */
	onEspConnected?: ( connected: boolean ) => void;
	/** Whether the component renders in the onboarding (setup wizard) context. */
	isOnboarding?: boolean;
	/** OAuth authorization URL, or false when none is needed. */
	authUrl?: string | false;
	/** Whether the parent's save request is in flight. */
	isSaving?: boolean;
	/** The currently selected provider. */
	provider?: string;
	/** Sets the currently selected provider. */
	setProvider?: ( provider?: string ) => void;
	/** Sets the OAuth authorization URL. */
	setAuthUrl?: ( authUrl: string | false ) => void;
	/** Locks or unlocks the subscription lists. */
	setLockedLists?: ( locked: boolean ) => void;
};

export const Settings = ( {
	onUpdate,
	onConfigured,
	onLabels,
	onLetterheadSetting,
	onMyAccountSettings,
	newslettersConfig,
	savedProvider = '',
	espConnected = false,
	onEspConnected = () => {},
	isOnboarding = true,
	authUrl = false,
	isSaving = false,
	provider,
	setProvider = () => {},
	setAuthUrl = () => {},
	setLockedLists = () => {},
}: SettingsProps ) => {
	const [ inFlight, setInFlight ] = useState( false );
	const [ error, setError ] = useState< NewslettersError | false >( false );
	const [ config, updateConfig ] = hooks.useObjectState< NewslettersWizardData >( {} );
	// Combine the local fetch/verify in-flight state with the parent's save
	// state so all editing controls are disabled while the outer Save is
	// in flight — prevents a race where a user changes the ESP between
	// "Save click" and "POST resolve".
	const isDisabled = inFlight || isSaving;
	// Handle provider updates.
	useEffect( () => {
		const newProvider = newslettersConfig?.newspack_newsletters_service_provider || '';
		if ( provider !== newProvider ) {
			setError( false );
			setProvider( newProvider );
		}
		// Unlock only the saved, connected provider (initial load or switch-back).
		// Kept outside the provider-change guard so a late `espConnected` still applies.
		const isSavedProvider = ! provider || newProvider === savedProvider;
		setLockedLists( ! ( newProvider && isSavedProvider && espConnected ) );
	}, [ newslettersConfig?.newspack_newsletters_service_provider, provider, savedProvider, espConnected ] );
	// Verify token for OAuth providers.
	useEffect( () => {
		verifyToken( newslettersConfig?.newspack_newsletters_service_provider );
	}, [ newslettersConfig?.newspack_newsletters_service_provider ] );

	const verifyToken = ( serviceProvider?: string ) => {
		setAuthUrl( false );
		if ( ! serviceProvider ) {
			return;
		}
		// Constant Contact is the only provider using an OAuth strategy.
		if ( 'constant_contact' !== serviceProvider ) {
			return;
		}
		setInFlight( true );
		apiFetch< { valid?: boolean; auth_url?: string } >( { path: `/newspack-newsletters/v1/${ serviceProvider }/verify_token` } )
			.then( response => {
				if ( ! response.valid && response.auth_url ) {
					setAuthUrl( response.auth_url );
				} else {
					setAuthUrl( false );
				}
			} )
			.catch( () => {
				setAuthUrl( false );
			} )
			.finally( () => {
				setInFlight( false );
			} );
	};

	const performConfigUpdate = ( update: ObjectStateUpdate< NewslettersWizardData > ) => {
		updateConfig( update );
		if ( onUpdate ) {
			const settings = isMyAccountTabEnabled() ? omitBy( update.settings, isMyAccountSetting ) : update.settings;
			onUpdate( mapValues( settings, property( 'value' ) ) as NewslettersConfigValues );
		}
	};
	const fetchConfiguration = () => {
		setError( false );
		apiFetch< NewslettersWizardData >( {
			path: '/newspack/v1/wizard/newspack-newsletters/settings',
		} )
			.then( response => {
				performConfigUpdate( response );
				if ( onConfigured ) {
					onConfigured( response?.configured === true );
				}
				onEspConnected( response?.esp_connected === true );
				if ( onLabels && response?.labels ) {
					onLabels( response.labels );
				}
				if ( onLetterheadSetting && response?.settings?.[ LETTERHEAD_KEY ] ) {
					onLetterheadSetting( response.settings[ LETTERHEAD_KEY ] );
				}
				if ( onMyAccountSettings && ! isMyAccountTabEnabled() ) {
					onMyAccountSettings( values( response?.settings ).filter( isMyAccountSetting ) );
				}
			} )
			.catch( setError );
	};
	const getSelectedProviderName = () => {
		const configItem = config.settings!.newspack_newsletters_service_provider;
		const value = configItem?.value;
		return configItem?.options?.find( option => option.value === value )?.name;
	};
	const handleAuth = () => {
		if ( authUrl ) {
			const authWindow = window.open( authUrl, 'esp_oauth', 'width=500,height=600' );
			authWindow!.opener = {
				verify: once( () => {
					window.location.reload();
				} ),
			};
		}
	};
	const saveNewslettersData = async () => {
		setError( false );
		setInFlight( true );
		apiFetch( {
			path: '/newspack/v1/wizard/newspack-newsletters/settings',
			method: 'POST',
			data: newslettersConfig,
		} ).finally( () => {
			setProvider( newslettersConfig?.newspack_newsletters_service_provider );
			verifyToken( newslettersConfig?.newspack_newsletters_service_provider );
			setLockedLists( false );
			setInFlight( false );
		} );
	};
	useEffect( fetchConfiguration, [] );
	const getSettingProps = ( key: string ) => ( {
		disabled: isDisabled,
		// Settings rendered through a value control (text, textarea, select) store a
		// string; the boolean arm of the value union only reaches the checkbox
		// control, which reads `checked` instead.
		value: ( config.settings![ key ]?.value || '' ) as string,
		checked: Boolean( config.settings![ key ]?.value ),
		label: config.settings![ key ]?.description,
		placeholder: config.settings![ key ]?.placeholder,
		options:
			config.settings![ key ]?.options?.map( option => ( {
				value: option.value,
				label: option.name,
			} ) ) || null,
		onChange: ( value: NewslettersSettingValue ) => performConfigUpdate( { settings: { [ key ]: { value } } } ),
	} );

	const providerSelectProps = config.settings ? getSettingProps( 'newspack_newsletters_service_provider' ) : null;

	const ESP_PROVIDER_KEY = 'newspack_newsletters_service_provider';

	const isESPSetting = ( setting: NewslettersSetting ) => setting.key === ESP_PROVIDER_KEY || !! setting.provider;
	const isPostSetting = ( setting: NewslettersSetting ) =>
		! setting.provider && setting.key !== ESP_PROVIDER_KEY && setting.key !== LETTERHEAD_KEY && ! isMyAccountSetting( setting );

	const renderSettingControl = ( setting: NewslettersSetting ) => {
		if ( isOnboarding && ! setting.onboarding ) {
			return null;
		}
		switch ( setting.type ) {
			case 'textarea': {
				const props = getSettingProps( setting.key );
				return (
					<TextareaControl
						key={ setting.key }
						label={ props.label }
						value={ props.value }
						placeholder={ props.placeholder }
						help={ config.settings![ setting.key ]?.help }
						onChange={ props.onChange }
						disabled={ props.disabled }
						rows={ 3 }
						__nextHasNoMarginBottom
					/>
				);
			}
			case 'select': {
				const props = getSettingProps( setting.key );
				return (
					<SelectControl
						key={ setting.key }
						{ ...props }
						options={ props.options || undefined }
						help={ config.settings![ setting.key ]?.help }
					/>
				);
			}
			case 'checkbox': {
				const props = getSettingProps( setting.key );
				return (
					<ToggleControl
						key={ setting.key }
						label={ props.label }
						checked={ props.checked }
						onChange={ props.onChange }
						disabled={ props.disabled }
						__nextHasNoMarginBottom
					/>
				);
			}
			default:
				return (
					<VStack key={ setting.key } spacing={ 2 }>
						<TextControl { ...getSettingProps( setting.key ) } withMargin={ false } />
						{ setting.help && setting.helpURL && (
							<p style={ { margin: 0 } }>
								<ExternalLink href={ setting.helpURL }>{ setting.help }</ExternalLink>
							</p>
						) }
					</VStack>
				);
		}
	};

	const espSettings = values( config.settings ).filter(
		setting => isESPSetting( setting ) && ( ! setting.provider || setting.provider === providerSelectProps?.value )
	);
	const postSettings = values( config.settings ).filter( isPostSetting );

	const providerOptions = ( config.settings?.newspack_newsletters_service_provider?.options || [] )
		.filter( opt => opt.value !== '' )
		.sort( ( a, b ) => {
			const aIdx = espProviderOrder.indexOf( a.value );
			const bIdx = espProviderOrder.indexOf( b.value );
			if ( aIdx === -1 && bIdx === -1 ) {
				return 0;
			}
			if ( aIdx === -1 ) {
				return 1;
			}
			if ( bIdx === -1 ) {
				return -1;
			}
			return aIdx - bIdx;
		} );
	const selectedProviderValue = providerSelectProps?.value;

	const renderAuthorizeBlock = () =>
		false !== authUrl && (
			<Card isSmall>
				<h3>{ __( 'Authorize Application', 'newspack-plugin' ) }</h3>
				<p>
					{ sprintf(
						// translators: %s is the name of the ESP.
						__( 'Authorize %s to connect to Newspack.', 'newspack-plugin' ),
						getSelectedProviderName()!
					) }
				</p>
				<Button isSecondary onClick={ handleAuth }>
					{ __( 'Authorize', 'newspack-plugin' ) }
				</Button>
			</Card>
		);

	const renderProviderControls = () => (
		<>
			{ error && (
				<WpNotice status="error" isDismissible={ false }>
					{ error?.message || __( 'Something went wrong.', 'newspack-plugin' ) }
				</WpNotice>
			) }
			{ 'campaign_monitor' === selectedProviderValue && (
				<WpNotice status="warning" isDismissible={ false }>
					<h2>{ __( 'Campaign Monitor support will be deprecated', 'newspack-plugin' ) }</h2>
					<p>{ __( 'Please connect a different service provider to ensure continued support.', 'newspack-plugin' ) }</p>
				</WpNotice>
			) }
			{ isOnboarding ? (
				values( config.settings )
					.filter( setting => ! setting.provider || setting.provider === selectedProviderValue )
					.map( renderSettingControl )
			) : (
				<>
					<Grid columns={ 2 } gutter={ 16 } noMargin>
						{ providerOptions.map( option => (
							<CardSettingsGroup
								key={ option.value }
								className="newspack-newsletters-esp-card"
								disabled={ isDisabled }
								iconElement={ espProviderOrder.includes( option.value ) ? <IntegrationIcon provider={ option.value } /> : null }
								title={ option.name }
								isActive={ option.value === selectedProviderValue }
								onEnable={ () => providerSelectProps!.onChange( option.value ) }
								onHeaderClick={ () => providerSelectProps!.onChange( option.value ) }
							/>
						) ) }
					</Grid>
					{ selectedProviderValue && (
						<>
							{ selectedProviderValue === 'constant_contact' && renderAuthorizeBlock() }
							{ espSettings.filter( s => s.provider === selectedProviderValue ).map( renderSettingControl ) }
						</>
					) }
				</>
			) }
			{ isOnboarding && (
				<HStack justify="flex-start" expanded={ false }>
					<Button disabled={ isDisabled } variant="primary" onClick={ saveNewslettersData }>
						{ __( 'Save', 'newspack-plugin' ) }
					</Button>
				</HStack>
			) }
		</>
	);

	if ( ! error && isEmpty( config ) ) {
		return (
			<HStack justify="center" className="newspack-newsletters-settings__loading">
				<Waiting />
			</HStack>
		);
	}

	return (
		<>
			{ config.configured === false && (
				<PluginInstaller
					plugins={ [ 'newspack-newsletters' ] }
					withoutFooterButton
					onStatus={ ( { complete } ) => complete && fetchConfiguration() }
				/>
			) }
			{ config.configured === true &&
				( isOnboarding ? (
					<VStack spacing={ 6 } className="newspack-newsletters-settings-stack">
						{ renderProviderControls() }
					</VStack>
				) : (
					<>
						<SplitSection.Root>
							<SplitSection.Header
								title={ __( 'Email Service Provider', 'newspack-plugin' ) }
								description={ __( 'Connect an email service provider (ESP) to author and send newsletters.', 'newspack-plugin' ) }
							/>
							<SplitSection.Content className="newspack-newsletters-settings-stack">{ renderProviderControls() }</SplitSection.Content>
						</SplitSection.Root>
						{ postSettings.length > 0 && (
							<>
								<Divider alignment="full-width" variant="tertiary" />
								<SplitSection.Root>
									<SplitSection.Header
										title={ __( 'Newsletter posts', 'newspack-plugin' ) }
										description={ __(
											'Settings for how published newsletters appear as posts on your site.',
											'newspack-plugin'
										) }
									/>
									<SplitSection.Content className="newspack-newsletters-settings-stack">
										{ postSettings.map( renderSettingControl ) }
									</SplitSection.Content>
								</SplitSection.Root>
							</>
						) }
					</>
				) ) }
		</>
	);
};

/**
 * Move one item of an array.
 *
 * @param items Items.
 * @param from  Index of the item to move.
 * @param to    Index it moves to.
 * @return A new array.
 */
const moveItem = < T, >( items: T[], from: number, to: number ): T[] => {
	const next = [ ...items ];
	const [ moved ] = next.splice( from, 1 );
	next.splice( to, 0, moved );
	return next;
};

/**
 * Group lists the way the reader's Newsletters page does: lists without a
 * section first, then each section in order, leaving out empty sections.
 *
 * @param lists    Lists, in order.
 * @param sections Sections, in order.
 * @return Groups holding at least one list.
 */
const groupListsBySection = ( lists: SubscriptionList[], sections: ListSection[] ) => {
	const groups: { section: ListSection | null; lists: SubscriptionList[] }[] = [
		{ section: null, lists: [] },
		...sections.map( section => ( { section, lists: [] } ) ),
	];
	lists.forEach( list => {
		const group = groups.find( candidate => candidate.section && candidate.section.id === list.section_id ) || groups[ 0 ];
		group.lists.push( list );
	} );
	return groups.filter( group => group.lists.length > 0 );
};

type SubscriptionListsProps = {
	/** Whether the lists are locked pending an ESP settings save. */
	lockedLists?: boolean;
	/** Called with the current lists whenever they change. */
	onUpdate?: ( lists: SubscriptionList[] ) => void;
	/** The currently selected provider. */
	provider?: string;
	/** Provider-specific labels from the settings endpoint. */
	labels?: NewslettersLabels;
	/** Incremented by the parent to force a refetch of the lists. */
	reloadToken?: number;
};

/**
 * An action queued for the wizard bridge while it is not ready yet.
 */
type PendingBridgeAction = {
	dispatch: () => void;
	fallbackUrl?: string;
	onUnavailable?: () => void;
};

export const SubscriptionLists = ( { lockedLists, onUpdate, provider, labels = {}, reloadToken = 0 }: SubscriptionListsProps ) => {
	const [ error, setError ] = useState< NewslettersError | false >( false );
	const [ inFlight, setInFlight ] = useState( false );
	const [ togglingIds, setTogglingIds ] = useState< Set< number | undefined > >( () => new Set() );
	const [ lists, setLists ] = useState< SubscriptionList[] >( [] );
	const [ sections, setSections ] = useState< ListSection[] >( [] );
	const [ sectionsSupported, setSectionsSupported ] = useState< boolean | null >( null );
	const [ sectionsLoadError, setSectionsLoadError ] = useState< NewslettersError | false >( false );
	const [ sectionsActionError, setSectionsActionError ] = useState< NewslettersError | false >( false );
	const [ listsActionError, setListsActionError ] = useState< NewslettersError | false >( false );
	const { addNotice } = useDispatch( WIZARD_STORE_NAMESPACE );
	const fallbackTimerRef = useRef< ReturnType< typeof setTimeout > | undefined >( undefined );
	// When the bridge isn't ready at click time, we queue the dispatch here
	// instead of firing it into the void. The bridge-mounted handler
	// (registered below) flushes this; the fallback timer navigates to the
	// legacy URL if the bridge never mounts.
	const pendingActionRef = useRef< PendingBridgeAction | null >( null );
	// Exposed by the reload-listener effect so other readiness paths (the
	// fallback timer, the dispatchOrQueue happy-path) can force a re-resolve
	// of listener names when the bridge becomes ready but its mounted-event
	// rename means our `BRIDGE_MOUNTED` listener never fired.
	const reattachReloadListenersRef = useRef< ( () => void ) | null >( null );

	const updateLists = ( updater: SubscriptionList[] | ( ( prev: SubscriptionList[] ) => SubscriptionList[] ) ) => {
		setLists( prev => {
			const nextLists = typeof updater === 'function' ? updater( prev ) : updater;
			if ( typeof onUpdate === 'function' ) {
				onUpdate( nextLists );
			}
			return nextLists;
		} );
	};
	const fetchLists = () => {
		setError( false );
		setInFlight( true );
		apiFetch< SubscriptionList[] >( {
			path: '/newspack-newsletters/v1/lists',
		} )
			.then( updateLists )
			.catch( setError )
			.finally( () => setInFlight( false ) );
	};
	const fetchSections = () => {
		setSectionsLoadError( false );
		apiFetch< ListSection[] >( { path: '/newspack-newsletters/v1/lists/sections' } )
			.then( response => {
				setSectionsSupported( true );
				setSections( Array.isArray( response ) ? response : [] );
			} )
			.catch( ( err: NewslettersError ) => {
				const supported = err?.code !== 'rest_no_route';
				setSectionsSupported( supported );
				if ( supported ) {
					setSectionsLoadError( err );
				}
			} );
	};
	const reorderSections = async ( from: number, to: number ) => {
		setSectionsActionError( false );
		const next = moveItem( sections, from, to );
		setSections( next );
		try {
			setSections(
				await apiFetch< ListSection[] >( {
					path: '/newspack-newsletters/v1/lists/sections/order',
					method: 'PUT',
					data: { ids: next.map( section => section.id ) },
				} )
			);
		} catch ( err ) {
			setSectionsActionError( err as NewslettersError );
			fetchSections();
		}
	};
	const reorderLists = async ( groupLists: SubscriptionList[], from: number, to: number ) => {
		setListsActionError( false );
		const moved = moveItem( groupLists, from, to );
		const ids = moved.map( list => list.db_id );
		updateLists( prev => {
			const slots = prev.map( ( row, index ) => ( ids.includes( row.db_id ) ? index : -1 ) ).filter( index => index >= 0 );
			const next = [ ...prev ];
			slots.forEach( ( slot, position ) => {
				next[ slot ] = moved[ position ];
			} );
			return next;
		} );
		try {
			await apiFetch( { path: '/newspack-newsletters/v1/lists/order', method: 'PUT', data: { ids } } );
		} catch ( err ) {
			setListsActionError( err as NewslettersError );
			fetchLists();
		}
	};
	const handleToggleActive = async ( list: SubscriptionList, next: boolean ) => {
		if ( ! list?.db_id ) {
			return;
		}
		const dbId = list.db_id;
		const previousActive = list.active;
		updateLists( prev => prev.map( row => ( row.db_id === dbId ? { ...row, active: next } : row ) ) );
		setTogglingIds( prev => {
			const updated = new Set( prev );
			updated.add( dbId );
			return updated;
		} );
		setError( false );
		try {
			const response = await apiFetch< Partial< SubscriptionList > >( {
				path: `/newspack-newsletters/v1/lists/${ dbId }`,
				method: 'PATCH',
				data: { active: next },
			} );
			updateLists( prev => prev.map( row => ( row.db_id === dbId ? { ...row, ...response } : row ) ) );
		} catch ( err ) {
			const fetchError = err as NewslettersError;
			updateLists( prev => prev.map( row => ( row.db_id === dbId ? { ...row, active: previousActive } : row ) ) );
			// `rest_no_route` means the PATCH /lists/{id} endpoint isn't
			// registered yet — the newsletters plugin needs the NEWS-2168
			// changes. Surface a friendlier message than WordPress's
			// generic "No route was found...".
			if ( fetchError?.code === 'rest_no_route' ) {
				setError( {
					message: __(
						'This action requires a newer version of Newspack Newsletters. Update the newsletters plugin and try again.',
						'newspack-plugin'
					),
				} );
			} else {
				setError( fetchError );
			}
		} finally {
			setTogglingIds( prev => {
				const updated = new Set( prev );
				updated.delete( dbId );
				return updated;
			} );
		}
	};

	useEffect( () => {
		setError( false );
		setListsActionError( false );
		setSectionsActionError( false );
		if ( provider && ! lockedLists ) {
			setLists( [] );
			fetchLists();
			fetchSections();
		}
	}, [ provider, lockedLists, reloadToken ] );

	useEffect( () => {
		const sectionNoticeFor = ( event: Event ) => {
			const live = getNNEvents();
			if ( [ NN_FALLBACK_EVENTS.SECTION_DELETED, live.SECTION_DELETED ].includes( event.type ) ) {
				return __( 'Section deleted.', 'newspack-plugin' );
			}
			if ( [ NN_FALLBACK_EVENTS.SECTION_SAVED, live.SECTION_SAVED ].includes( event.type ) ) {
				return 'add' === ( event as CustomEvent< { mode?: string } > ).detail?.mode
					? __( 'Section added.', 'newspack-plugin' )
					: __( 'Section saved.', 'newspack-plugin' );
			}
			return null;
		};
		const reload = ( event: Event ) => {
			fetchLists();
			fetchSections();
			const message = sectionNoticeFor( event );
			if ( message ) {
				addNotice( { id: 'newsletters-section-changed', type: 'success', message } );
			}
		};
		// Listen on both the fallback names and any names exposed on
		// `window.newspackNewslettersEvents` so this still fires if the
		// bridge ships a renamed event in a future version. Set
		// deduplicates when the two are identical (the case today).
		const collectNames = () => {
			const live = getNNEvents();
			const names = ( ...candidates: ( string | undefined )[] ) => new Set( candidates.filter( Boolean ) as string[] );
			return {
				saved: names( NN_FALLBACK_EVENTS.LOCAL_LIST_SAVED, live.LOCAL_LIST_SAVED, NN_FALLBACK_EVENTS.SECTION_SAVED, live.SECTION_SAVED ),
				deleted: names(
					NN_FALLBACK_EVENTS.LOCAL_LIST_DELETED,
					live.LOCAL_LIST_DELETED,
					NN_FALLBACK_EVENTS.SECTION_DELETED,
					live.SECTION_DELETED
				),
			};
		};

		let { saved, deleted } = collectNames();
		const attach = () => {
			saved.forEach( name => document.addEventListener( name, reload ) );
			deleted.forEach( name => document.addEventListener( name, reload ) );
		};
		const detach = () => {
			saved.forEach( name => document.removeEventListener( name, reload ) );
			deleted.forEach( name => document.removeEventListener( name, reload ) );
		};

		attach();

		const reattachIfChanged = () => {
			const next = collectNames();
			const changed = [ ...next.saved ].some( n => ! saved.has( n ) ) || [ ...next.deleted ].some( n => ! deleted.has( n ) );
			if ( ! changed ) {
				return;
			}
			detach();
			saved = next.saved;
			deleted = next.deleted;
			attach();
		};
		// Expose to other readiness paths (fallback timer / immediate
		// dispatch) so they can also force a re-resolve when the bridge
		// becomes ready by a path other than our BRIDGE_MOUNTED listener.
		reattachReloadListenersRef.current = reattachIfChanged;

		// If the bridge wasn't ready at mount, re-resolve event names when
		// it announces itself. The bridge dispatches BRIDGE_MOUNTED using
		// whatever names it exposes, so listen on both the fallback name
		// and the live name.
		const bridgeMountedNames = new Set( [ NN_FALLBACK_EVENTS.BRIDGE_MOUNTED, getNNEvents().BRIDGE_MOUNTED ] );
		const onBridgeMounted = () => {
			// Flush any action queued while the bridge wasn't ready — the
			// original dispatch fired into the void, so replay it now that
			// listeners are guaranteed to be installed.
			const pending = pendingActionRef.current;
			if ( pending ) {
				pendingActionRef.current = null;
				clearTimeout( fallbackTimerRef.current );
				pending.dispatch();
			}
			reattachIfChanged();
		};
		bridgeMountedNames.forEach( name => document.addEventListener( name, onBridgeMounted ) );

		return () => {
			detach();
			bridgeMountedNames.forEach( name => document.removeEventListener( name, onBridgeMounted ) );
			reattachReloadListenersRef.current = null;
		};
	}, [] );

	// Clear the fallback timer on unmount — otherwise a scheduled redirect
	// would fire after the component is gone, navigating the user away
	// unexpectedly.
	useEffect( () => () => clearTimeout( fallbackTimerRef.current ), [] );

	// Dispatch a bridge event, or queue it for replay if the bridge isn't
	// ready yet. Dispatching while the bridge has no listeners installed
	// would silently drop the event — the queue + BRIDGE_MOUNTED flush
	// guarantees delivery, with a 500ms fallback to the legacy URL if the
	// bridge never shows up. The event KEY is stored (not the resolved
	// name) so a late-mounting bridge that exposes renamed events still
	// receives the correctly-named replay.
	const dispatchOrQueue = (
		eventKey: keyof NewslettersBridgeEvents,
		detail: unknown,
		{ fallbackUrl, onUnavailable }: { fallbackUrl?: string; onUnavailable?: () => void } = {}
	) => {
		const dispatch = () => document.dispatchEvent( new CustomEvent( getNNEvents()[ eventKey ], { detail } ) );
		if ( isBridgeReady() ) {
			// Any prior queued action from before the bridge was ready is
			// stale now — clear it so the armed fallback timer can't
			// double-dispatch it after this call.
			pendingActionRef.current = null;
			clearTimeout( fallbackTimerRef.current );
			// Bridge may have become ready via a renamed BRIDGE_MOUNTED we
			// didn't observe — make sure our reload listeners are on the
			// live names before the dispatch produces save/delete events.
			reattachReloadListenersRef.current?.();
			dispatch();
			return;
		}
		pendingActionRef.current = { dispatch, fallbackUrl, onUnavailable };
		clearTimeout( fallbackTimerRef.current );
		if ( ! fallbackUrl && ! onUnavailable ) {
			return;
		}
		fallbackTimerRef.current = setTimeout( () => {
			const pending = pendingActionRef.current;
			pendingActionRef.current = null;
			if ( ! pending ) {
				return;
			}
			// Belt-and-braces: if the bridge IS ready but its BRIDGE_MOUNTED
			// event was renamed (so our listener missed it), flush the queue
			// instead of navigating — the dispatch will land on the live
			// listeners that the readiness flag implies. Also re-resolve
			// reload-listener names so subsequent save/delete events from
			// the bridge still trigger a list refresh.
			if ( isBridgeReady() ) {
				reattachReloadListenersRef.current?.();
				pending.dispatch();
				return;
			}
			if ( pending.fallbackUrl ) {
				window.location.href = pending.fallbackUrl;
				return;
			}
			pending.onUnavailable?.();
		}, NN_FALLBACK_TIMEOUT_MS );
	};

	const bridgeUnavailableMessage = () => ( {
		message: __(
			'This action requires a newer version of Newspack Newsletters. Update the newsletters plugin and try again.',
			'newspack-plugin'
		),
	} );
	const bridgeUnavailableError = () => setListsActionError( bridgeUnavailableMessage() );
	const sectionsBridgeUnavailableError = () => setSectionsActionError( bridgeUnavailableMessage() );

	const dispatchOpenAdd = () => {
		dispatchOrQueue( 'OPEN_MODAL', { mode: 'add' }, { fallbackUrl: newspack_newsletters_wizard.new_subscription_lists_url } );
	};
	const dispatchOpenEdit = ( list: SubscriptionList, kind: 'local' | 'esp' ) => {
		dispatchOrQueue( 'OPEN_MODAL', { mode: 'edit', kind, list }, { fallbackUrl: list?.edit_link } );
	};
	const dispatchConfirmDelete = ( list: SubscriptionList ) => {
		// No safe legacy delete URL, so surface a notice instead of navigating.
		dispatchOrQueue( 'OPEN_CONFIRM_DELETE', { list }, { onUnavailable: bridgeUnavailableError } );
	};
	const dispatchOpenSection = ( section?: ListSection ) => {
		dispatchOrQueue( 'OPEN_SECTION_MODAL', section ? { section } : {}, { onUnavailable: sectionsBridgeUnavailableError } );
	};
	const dispatchConfirmDeleteSection = ( section: ListSection ) => {
		dispatchOrQueue( 'OPEN_SECTION_CONFIRM_DELETE', { section }, { onUnavailable: sectionsBridgeUnavailableError } );
	};

	if ( ! inFlight && ! lists?.length && ! error && ! lockedLists ) {
		return null;
	}

	const showAddNew = !! newspack_newsletters_wizard.new_subscription_lists_url;
	const showSections = sectionsSupported === true;
	const hasSections = showSections && sections.length > 0;
	const listsDisabled = inFlight || togglingIds.size > 0;

	const toListItem = ( list: SubscriptionList ) => {
		const isLocal = 'local' === list?.type;
		const actions: { label: string; action: () => void; destructive?: boolean }[] = [
			{
				label: __( 'Edit', 'newspack-plugin' ),
				action: () => dispatchOpenEdit( list, isLocal ? 'local' : 'esp' ),
			},
		];
		if ( isLocal ) {
			actions.push( {
				label: __( 'Delete', 'newspack-plugin' ),
				action: () => dispatchConfirmDelete( list ),
				destructive: true,
			} );
		}
		const badgeLabel = isLocal ? __( 'Local', 'newspack-plugin' ) : list.type_label;
		return {
			id: list.db_id || list.id || list.name,
			title: list.name,
			description: list.description || undefined,
			badge: badgeLabel ? { label: badgeLabel } : undefined,
			toggleChecked: !! list.active,
			onToggleChange: () => handleToggleActive( list, ! list.active ),
			actions,
			actionsLabel: sprintf(
				// translators: %s is the list name.
				__( 'Actions for %s', 'newspack-plugin' ),
				list.name
			),
		};
	};

	return (
		<>
			{ ! lockedLists && showSections && lists.length > 0 && (
				<>
					<Divider alignment="full-width" variant="tertiary" />
					<SplitSection.Root>
						<SplitSection.Header
							title={ __( 'Newsletter Sections', 'newspack-plugin' ) }
							description={ __(
								'Group lists under headings on the Newsletters page in My Account. Readers see the sections in this order.',
								'newspack-plugin'
							) }
						/>
						<SplitSection.Content className="newspack-newsletters-settings-stack">
							{ sectionsLoadError && (
								<WpNotice status="error" isDismissible={ false } politeness="polite">
									{ sectionsLoadError.message || __( 'Something went wrong.', 'newspack-plugin' ) }
								</WpNotice>
							) }
							{ sectionsActionError && (
								<WpNotice status="error" isDismissible={ false }>
									{ sectionsActionError.message || __( 'Something went wrong.', 'newspack-plugin' ) }
								</WpNotice>
							) }
							{ sections.length > 0 && (
								<CardSortableList
									disabled={ inFlight }
									items={ sections.map( section => ( {
										id: section.id,
										title: section.name,
										description: section.description || undefined,
										actions: [
											{ label: __( 'Edit', 'newspack-plugin' ), action: () => dispatchOpenSection( section ) },
											{
												label: __( 'Delete', 'newspack-plugin' ),
												action: () => dispatchConfirmDeleteSection( section ),
												destructive: true,
											},
										],
										actionsLabel: sprintf(
											// translators: %s is the section name.
											__( 'Actions for %s', 'newspack-plugin' ),
											section.name
										),
									} ) ) }
									onDragCallback={ reorderSections }
								/>
							) }
							{ sections.length === 0 && ! sectionsLoadError && (
								<Text>{ __( 'No sections yet. Add one to group your lists under a heading.', 'newspack-plugin' ) }</Text>
							) }
							<HStack expanded={ false } justify="flex-start">
								<Button variant="secondary" onClick={ () => dispatchOpenSection() }>
									{ __( 'Add Section', 'newspack-plugin' ) }
								</Button>
							</HStack>
						</SplitSection.Content>
					</SplitSection.Root>
				</>
			) }
			<Divider alignment="full-width" variant="tertiary" />
			<SplitSection.Root>
				<SplitSection.Header
					title={ __( 'Subscription lists', 'newspack-plugin' ) }
					description={ __( 'Manage the lists available to readers for subscription.', 'newspack-plugin' ) }
				/>
				<SplitSection.Content className="newspack-newsletters-settings-stack">
					{ lockedLists && (
						<WpNotice status="warning" isDismissible={ false }>
							{ __( 'Please save your ESP settings before changing your subscription lists.', 'newspack-plugin' ) }
						</WpNotice>
					) }
					{ ! lockedLists && error && (
						<WpNotice status="error" isDismissible={ false }>
							{ error?.message || __( 'Something went wrong.', 'newspack-plugin' ) }
						</WpNotice>
					) }
					{ ! lockedLists && ! error && listsActionError && (
						<WpNotice status="error" isDismissible={ false }>
							{ listsActionError.message || __( 'Something went wrong.', 'newspack-plugin' ) }
						</WpNotice>
					) }
					{ inFlight && ! lists?.length && ! error && (
						<HStack justify="center" className="newspack-newsletters-settings__loading">
							<Waiting />
						</HStack>
					) }
					{ ! lockedLists &&
						! error &&
						groupListsBySection( lists, hasSections ? sections : [] ).map( group => (
							<VStack key={ group.section?.id || 0 } spacing={ 3 }>
								{ hasSections && (
									<VStack spacing={ 1 }>
										{ /* eslint-disable-next-line jsx-a11y/heading-has-content -- content is supplied via the Text children through @wordpress/ui's render prop. */ }
										<Text variant="heading-sm" render={ <h3 /> }>
											{ group.section ? group.section.name : __( 'Without a section', 'newspack-plugin' ) }
										</Text>
										{ ! group.section && (
											<Text variant="body-sm">
												{ __( 'Lists without a section appear first, above the sections.', 'newspack-plugin' ) }
											</Text>
										) }
									</VStack>
								) }
								{ showSections ? (
									<CardSortableList
										headingLevel={ hasSections ? 4 : 3 }
										disabled={ listsDisabled }
										items={ group.lists.map( toListItem ) }
										onDragCallback={ ( from, to ) => reorderLists( group.lists, from, to ) }
									/>
								) : (
									<Stack direction="column" gap="lg">
										{ group.lists.map( toListItem ).map( item => (
											<Disabled key={ item.id } isDisabled={ listsDisabled }>
												<CardListRow item={ item } headingLevel={ 3 } />
											</Disabled>
										) ) }
									</Stack>
								) }
							</VStack>
						) ) }
					{ ! lockedLists && ! error && showAddNew && (
						<>
							<Divider alignment="none" variant="default" marginTop={ 0 } marginBottom={ 0 } />
							<VStack spacing={ 3 }>
								<p style={ { margin: 0 } }>
									{ labels?.local_list_explanation
										? sprintf(
												// translators: %s is the provider-specific local list label, e.g. "Mailchimp Group" or "Active Campaign Tag".
												__( 'Local lists are managed in WordPress and synced to your ESP as: %s.', 'newspack-plugin' ),
												labels.local_list_explanation
										  )
										: __( 'Local lists are managed in WordPress and synced to an entity in your ESP.', 'newspack-plugin' ) }
								</p>
								<HStack expanded={ false } justify="flex-start">
									<Button variant="secondary" onClick={ dispatchOpenAdd }>
										{ __( 'Add new local list', 'newspack-plugin' ) }
									</Button>
								</HStack>
							</VStack>
						</>
					) }
				</SplitSection.Content>
			</SplitSection.Root>
		</>
	);
};

const NewslettersSettings = () => {
	const [ { newslettersConfig }, updateConfiguration ] = hooks.useObjectState< { newslettersConfig?: NewslettersConfigValues } >( {} );
	const [ provider, setProvider ] = useState< string | undefined >( '' );
	const [ lockedLists, setLockedLists ] = useState( false );
	const [ authUrl, setAuthUrl ] = useState< string | false >( false );
	const [ inFlight, setInFlight ] = useState( false );
	const [ error, setError ] = useState< NewslettersError | false >( false );
	const [ savedConfig, setSavedConfig ] = useState< NewslettersConfigValues | null | undefined >( null );
	const [ labels, setLabels ] = useState< NewslettersLabels >( {} );
	const [ letterheadSetting, setLetterheadSetting ] = useState< NewslettersSetting | null >( null );
	const [ myAccountSettings, setMyAccountSettings ] = useState< NewslettersSetting[] >( [] );
	const [ isConfigured, setIsConfigured ] = useState( false );
	const [ espConnected, setEspConnected ] = useState( false );
	const [ listsReloadToken, setListsReloadToken ] = useState( 0 );
	const { setHeaderData, addNotice } = useDispatch( WIZARD_STORE_NAMESPACE );

	useEffect( () => {
		if ( savedConfig === null && newslettersConfig && Object.keys( newslettersConfig ).length > 0 ) {
			setSavedConfig( newslettersConfig );
		}
	}, [ newslettersConfig, savedConfig ] );

	const isDirty = savedConfig !== null && JSON.stringify( newslettersConfig ) !== JSON.stringify( savedConfig );

	// Only seed `letterheadSetting` once. The setting metadata is stable —
	// subsequent fetches would re-set the same value and churn renders.
	const handleLetterheadSetting = useCallback( ( setting: NewslettersSetting ) => {
		setLetterheadSetting( prev => ( prev ? prev : setting ) );
	}, [] );

	const handleMyAccountSettings = useCallback( ( settings: NewslettersSetting[] ) => {
		setMyAccountSettings( prev => ( prev.length ? prev : settings ) );
	}, [] );

	const saveSettings = useCallback( async () => {
		// Snapshot the payload before the await so `savedConfig` reflects the
		// exact data sent to the server, even if the user edits the form
		// while the request is in flight.
		const payload = newslettersConfig;
		setError( false );
		setInFlight( true );
		try {
			const response = await apiFetch< NewslettersWizardData >( {
				path: '/newspack/v1/wizard/newspack-newsletters/settings',
				method: 'POST',
				data: payload,
			} );
			const savedProviderValue = savedConfig?.newspack_newsletters_service_provider;
			const nextProviderValue = payload?.newspack_newsletters_service_provider;
			const connected = response?.esp_connected === true;
			setProvider( nextProviderValue );
			setEspConnected( connected );
			setLockedLists( ! connected );
			// Same provider still connected but credentials changed (key rotation):
			// nudge the lists to refetch, since provider and lock state didn't change.
			if (
				connected &&
				nextProviderValue === savedProviderValue &&
				providerSettingsSignature( payload, response?.settings, nextProviderValue ) !==
					providerSettingsSignature( savedConfig || {}, response?.settings, nextProviderValue )
			) {
				setListsReloadToken( token => token + 1 );
			}
			setSavedConfig( payload );
			if ( response?.labels ) {
				setLabels( response.labels );
			}
			addNotice( {
				id: 'newsletters-settings-saved',
				type: 'success',
				message: __( 'Settings saved.', 'newspack-plugin' ),
			} );
		} catch ( err ) {
			setError( err as NewslettersError );
		} finally {
			setInFlight( false );
		}
	}, [ newslettersConfig, savedConfig, addNotice ] );

	useEffect( () => {
		setHeaderData( {
			sectionName: __( 'Settings', 'newspack-plugin' ),
			actions: [
				{
					type: 'primary',
					label: __( 'Save', 'newspack-plugin' ),
					action: saveSettings,
					disabled: inFlight || ! isDirty,
				},
			],
		} );
	}, [ inFlight, isDirty, saveSettings, setHeaderData ] );

	const { confirmDialog: navBlockDialog } = useUnsavedChangesDialog( {
		when: isDirty && ! inFlight,
	} );

	return (
		<>
			{ navBlockDialog }
			{ error && (
				<WpNotice status="error" isDismissible={ false }>
					{ error?.message || __( 'Something went wrong.', 'newspack-plugin' ) }
				</WpNotice>
			) }
			<Settings
				isOnboarding={ false }
				isSaving={ inFlight }
				onUpdate={ config => updateConfiguration( { newslettersConfig: config } ) }
				onConfigured={ setIsConfigured }
				onLabels={ setLabels }
				onLetterheadSetting={ handleLetterheadSetting }
				onMyAccountSettings={ handleMyAccountSettings }
				authUrl={ authUrl }
				newslettersConfig={ newslettersConfig }
				savedProvider={ savedConfig?.newspack_newsletters_service_provider || '' }
				espConnected={ espConnected }
				onEspConnected={ setEspConnected }
				provider={ provider }
				setProvider={ setProvider }
				setAuthUrl={ setAuthUrl }
				setLockedLists={ setLockedLists }
			/>
			{ provider !== 'manual' && (
				<SubscriptionLists lockedLists={ lockedLists } provider={ provider } labels={ labels } reloadToken={ listsReloadToken } />
			) }
			{ myAccountSettings.length > 0 && (
				<>
					<Divider alignment="full-width" variant="tertiary" />
					<SplitSection.Root>
						<SplitSection.Header
							title={ __( 'My Account', 'newspack-plugin' ) }
							description={ __( 'Optional. What readers see on the Newsletters page in My Account.', 'newspack-plugin' ) }
						/>
						<SplitSection.Content>
							<MyAccountFields
								settings={ myAccountSettings }
								values={ mapValues( newslettersConfig || {}, value =>
									value === false || value === null || value === undefined ? '' : String( value )
								) }
								onChange={ ( key, value ) => updateConfiguration( { newslettersConfig: { [ key ]: value } } ) }
								disabled={ inFlight }
							/>
						</SplitSection.Content>
					</SplitSection.Root>
				</>
			) }
			{ isConfigured && <Tracking /> }
			{ letterheadSetting && (
				<>
					<Divider alignment="full-width" variant="tertiary" />
					<SplitSection.Root>
						<SplitSection.Header
							title={ __( 'Letterhead', 'newspack-plugin' ) }
							description={ __( 'Connect Letterhead to insert promotions into your newsletters.', 'newspack-plugin' ) }
						/>
						<SplitSection.Content className="newspack-newsletters-settings-stack">
							<VStack spacing={ 2 }>
								<TextControl
									label={ letterheadSetting.description }
									value={ newslettersConfig?.[ letterheadSetting.key ] || '' }
									onChange={ ( value: string ) =>
										updateConfiguration( { newslettersConfig: { [ letterheadSetting.key ]: value } } )
									}
									disabled={ inFlight }
									withMargin={ false }
								/>
								{ letterheadSetting.help && letterheadSetting.helpURL && (
									<p style={ { margin: 0 } }>
										<ExternalLink href={ letterheadSetting.helpURL }>{ letterheadSetting.help }</ExternalLink>
									</p>
								) }
							</VStack>
						</SplitSection.Content>
					</SplitSection.Root>
				</>
			) }
		</>
	);
};

export default NewslettersSettings;
