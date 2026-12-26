/* global newspackAudience */

/**
 * Configuration
 */

/**
 * WordPress dependencies.
 */
import { __ } from '@wordpress/i18n';
import { useEffect, useState, forwardRef } from '@wordpress/element';

/**
 * Internal dependencies.
 */
import Setup from './setup';
import Campaign from './campaign';
import Complete from './complete';
import { withWizard } from '../../../../../packages/components/src';
import type { WithWizardInjectedProps } from '../../../../../packages/components/src/with-wizard';
import type { TabbedNavigationItem } from '../../../../../packages/components/src/tabbed-navigation';
import Router from '../../../../../packages/components/src/proxied-imports/router';
import ContentGating from './content-gating';
import Payment from './payment';
import { useWizardData } from '../../../../../packages/components/src/wizard/store/utils';
import PlatformSelection from '../../components/platform-selection';
import AdvancedSettings from './advanced-settings';
import MyAccount from './my-account';
// NPPD-1538: Emails relocated under Audience > Configuration; grafted into
// the existing chooser/platform-toggle setup flow as a tab + route.
import Emails from './emails';

const { HashRouter, Redirect, Route, Switch } = Router;

const ROOT = [ { label: __( 'Audience Management', 'newspack-plugin' ) } ];

function AudienceWizard( { pluginRequirements, wizardApiFetch }: WithWizardInjectedProps, ref: React.ForwardedRef< HTMLDivElement > ) {
	const [ inFlight, setInFlight ] = useState( false );
	const [ config, setConfig ] = useState< Config >( {} );
	const [ prerequisites, setPrerequisites ] = useState< AudienceSetupSharedProps[ 'prerequisites' ] >( null );
	const [ error, setError ] = useState< false | WpFetchError >( false );
	const [ espSyncErrors, setEspSyncErrors ] = useState< Record< string, string > | string[] >( [] );
	const [ requiredPlugins, setRequiredPlugins ] = useState< Record< string, boolean > >( {} );
	const [ configLoaded, setConfigLoaded ] = useState( false );
	const [ verificationRequiredByGates, setVerificationRequiredByGates ] = useState< VerificationRequiredGate[] >( [] );
	const [ signInMedia, setSignInMedia ] = useState< SignInMedia >();

	const fetchConfig = () => {
		setError( false );
		setInFlight( true );
		return wizardApiFetch( {
			path: '/newspack/v1/wizard/newspack-audience/audience-management',
		} )
			.then( response => {
				const {
					config: fetchedConfig,
					prerequisites_status,
					required_plugins,
					can_esp_sync,
					verification_required_by_gates,
					sign_in_media,
				} = response as AudienceManagementResponse;
				setPrerequisites( prerequisites_status );
				setRequiredPlugins( required_plugins || {} );
				setConfig( fetchedConfig );
				setEspSyncErrors( can_esp_sync.errors );
				setSignInMedia( sign_in_media );
				setVerificationRequiredByGates( verification_required_by_gates || [] );
				setConfigLoaded( true );
			} )
			.catch( setError )
			.finally( () => setInFlight( false ) );
	};
	const updateConfig = ( key: string, val: unknown ) => {
		setConfig( { ...config, [ key ]: val } as Config );
	};
	const saveConfig = ( data: Partial< Config > ) => {
		setError( false );
		setInFlight( true );
		return wizardApiFetch( {
			path: '/newspack/v1/wizard/newspack-audience/audience-management',
			method: 'post',
			quiet: true,
			data,
		} )
			.then( response => {
				const {
					config: fetchedConfig,
					prerequisites_status,
					required_plugins,
					can_esp_sync,
					verification_required_by_gates,
					sign_in_media,
				} = response as AudienceManagementResponse;
				setPrerequisites( prerequisites_status );
				setRequiredPlugins( required_plugins || {} );
				setConfig( fetchedConfig );
				setEspSyncErrors( can_esp_sync.errors );
				setSignInMedia( sign_in_media );
				// The update endpoint omits verification_required_by_gates (saving an
				// unrelated setting can't change the gate list), so preserve whatever the
				// initial GET fetched. Skip + activate endpoints behave the same way.
				if ( Array.isArray( verification_required_by_gates ) ) {
					setVerificationRequiredByGates( verification_required_by_gates );
				}
			} )
			.catch( setError )
			.finally( () => setInFlight( false ) );
	};
	// Applies saved values for the given keys only, so unsaved edits to the rest of the config survive.
	const mergeConfig = ( values: Partial< Config > ) => setConfig( current => ( { ...current, ...values } ) );

	useEffect( () => {
		window.scrollTo( 0, 0 );
		fetchConfig();
	}, [] );

	const paymentData = useWizardData< AudienceDonationsWizardData >( 'newspack-audience/payment' );
	const platform = paymentData?.platform_data?.platform;
	const platformSelected = paymentData?.platform_data?.platform_selected;
	// `null` = undecided until config + payment data load. Driven by local state (not the
	// live values) so the chooser stays mounted while plugins auto-install and while enabling
	// — the saves flip platform_selected/enabled before the flow finishes. Open the chooser
	// when no platform has been chosen OR Audience Management is disabled, so a disabled site
	// lands on the platform/enable screen rather than the (active-looking) configuration page.
	const [ showChooser, setShowChooser ] = useState< boolean | null >( null );
	useEffect( () => {
		if ( showChooser === null && configLoaded && typeof platformSelected === 'boolean' ) {
			setShowChooser( ! platformSelected || ! config.enabled );
		}
	}, [ platformSelected, configLoaded, config.enabled, showChooser ] );
	const chooserOpen = showChooser === true;

	// Emails tab shows when Reader Activation is enabled OR Newspack is the
	// reader-revenue platform (auth/account emails need RA; commerce emails
	// fire on the Newspack platform even with RA off). `config.enabled` is the
	// live RA state; the platform comes from the SSR isNewspackPlatform flag.
	// Keep in sync with the server-side list scoping in
	// Emails_Section::api_get_email_settings().
	const isNewspackPlatform = Boolean( newspackAudience.emails?.isNewspackPlatform );
	const showEmails = Boolean( config.enabled ) || isNewspackPlatform;

	const rawTabs: ( TabbedNavigationItem | false | undefined )[] = chooserOpen
		? []
		: [
				{
					label: config.enabled ? __( 'Configuration', 'newspack-plugin' ) : __( 'Setup', 'newspack-plugin' ),
					path: '/',
					breadcrumbs: [ ...ROOT, { label: config.enabled ? __( 'Configuration', 'newspack-plugin' ) : __( 'Setup', 'newspack-plugin' ) } ],
				},
				config.enabled &&
					newspackAudience.has_memberships && {
						label: __( 'Content Gating', 'newspack-plugin' ),
						path: '/content-gating',
						breadcrumbs: [ ...ROOT, { label: __( 'Content Gating', 'newspack-plugin' ) } ],
					},
				[ 'wc', 'nrh' ].includes( platform as string ) && {
					label: __( 'Checkout & Payment', 'newspack-plugin' ),
					path: '/payment',
					breadcrumbs: [ ...ROOT, { label: __( 'Checkout & Payment', 'newspack-plugin' ) } ],
				},
				// NPPD-1538: Emails screen under Audience > Configuration.
				showEmails && {
					label: __( 'Emails', 'newspack-plugin' ),
					path: '/emails',
					breadcrumbs: [ ...ROOT, { label: __( 'Emails', 'newspack-plugin' ) } ],
				},
				config.enabled && {
					label: __( 'My Account', 'newspack-plugin' ),
					path: '/my-account',
					breadcrumbs: [ ...ROOT, { label: __( 'My Account', 'newspack-plugin' ) } ],
				},
				// "Advanced settings" hosts the Group labels override, which only makes
				// sense when the Newspack Content Gate / Group subscriptions feature is on.
				newspackAudience.is_newspack_feature_enabled && {
					label: __( 'Advanced Settings', 'newspack-plugin' ),
					path: '/advanced-settings',
					breadcrumbs: [ ...ROOT, { label: __( 'Advanced Settings', 'newspack-plugin' ) } ],
				},
		  ];
	const tabs = rawTabs.filter( ( tab ): tab is TabbedNavigationItem => Boolean( tab ) );

	const getSharedProps = ( configKey: string, type: string = 'checkbox' ) => {
		const props: { onChange: ( val: string | boolean ) => void; disabled?: boolean; checked?: boolean; value?: string } = {
			onChange: ( val: string | boolean ) => updateConfig( configKey, val ),
		};
		if ( configKey !== 'enabled' ) {
			props.disabled = inFlight;
		}
		switch ( type ) {
			case 'checkbox':
				props.checked = Boolean( config[ configKey as keyof Config ] );
				break;
			case 'text':
				props.value = ( config[ configKey as keyof Config ] as string ) || '';
				break;
		}

		return props;
	};

	const props: AudienceSetupSharedProps = {
		headerText: __( 'Audience Management', 'newspack-plugin' ),
		tabbedNavigation: tabs,
		wizardApiFetch,
		inFlight,
		error,
		fetchConfig,
		updateConfig,
		saveConfig,
		mergeConfig,
		setInFlight,
		setError,
		getSharedProps,
		espSyncErrors,
		prerequisites,
		config,
		requiredPlugins,
		onChangePlatform: () => setShowChooser( true ),
		platform,
		verificationRequiredByGates,
		signInMedia,
		setSignInMedia,
	};

	return (
		<div ref={ ref }>
			<HashRouter hashType="slash">
				<Switch>
					{ pluginRequirements }
					<Route
						path="/"
						exact
						render={ () =>
							chooserOpen ? (
								<PlatformSelection
									{ ...props }
									tabbedNavigation={ undefined }
									breadcrumbItems={ ROOT }
									platformSelected={ platformSelected }
									showEnableToggle={ platformSelected }
									onComplete={ () => {
										setShowChooser( false );
										fetchConfig();
									} }
									onCancel={ platformSelected && config.enabled ? () => setShowChooser( false ) : undefined }
								/>
							) : (
								<Setup { ...props } />
							)
						}
					/>
					<Route path="/content-gating" render={ () => <ContentGating { ...props } /> } />
					<Route path="/payment" render={ () => <Payment { ...props } /> } />
					{ newspackAudience.is_newspack_feature_enabled && (
						<Route path="/advanced-settings" render={ () => <AdvancedSettings { ...props } /> } />
					) }
					<Redirect from="/groups" to="/advanced-settings" />
					<Route
						path="/my-account"
						render={ () => ( configLoaded && ! config.enabled ? <Redirect to="/" /> : <MyAccount { ...props } /> ) }
					/>
					<Route
						path="/emails"
						render={ () =>
							// Only redirect once config has loaded — config.enabled is
							// async, so redirecting on first render would bounce a
							// deep-link/refresh to #/emails before showEmails is known.
							configLoaded && ! showEmails ? (
								<Redirect to="/" />
							) : (
								<Emails { ...props } className="newspack-wizard__content--full-width" />
							)
						}
					/>
					<Route
						path="/campaign"
						render={ () =>
							configLoaded && ! config.enabled ? <Redirect to="/" /> : <Campaign { ...props } breadcrumbItems={ ROOT } />
						}
					/>
					<Route
						path="/complete"
						render={ () =>
							configLoaded && ! config.enabled ? <Redirect to="/" /> : <Complete { ...props } breadcrumbItems={ ROOT } />
						}
					/>
					<Redirect to="/" />
				</Switch>
			</HashRouter>
		</div>
	);
}

export default withWizard( forwardRef( AudienceWizard ) );
