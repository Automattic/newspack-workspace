/**
 * WordPress dependencies.
 */
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { useDispatch } from '@wordpress/data';
import { forwardRef, useState, useEffect, useCallback } from '@wordpress/element';

/**
 * Internal dependencies.
 */
import { Wizard, withWizard } from '../../../../../packages/components/src';
import { WIZARD_STORE_NAMESPACE } from '../../../../../packages/components/src/wizard/store';
import { SettingsSection } from './settings-section';
import { ConfigureView } from './configure-view';
import { LogsView, getLogsTabs } from './logs-view';
import type { IntegrationFieldValue, IntegrationPendingChanges, IntegrationsSettings } from './constants';

const API_PATH = '/newspack/v1/wizard/newspack-audience-integrations/settings';

// Minimum time the Activate action stays busy, even when the request is faster.
const MIN_ACTIVATION_BUSY_MS = 2000;

const INTEGRATIONS_BREADCRUMBS = [
	{ label: __( 'Audience Management', 'newspack-plugin' ) },
	{ label: __( 'Integrations', 'newspack-plugin' ), url: '#/settings' },
];

const AudienceIntegrations = ( props: object, ref: React.ForwardedRef< HTMLDivElement > ) => {
	const [ integrations, setIntegrations ] = useState< IntegrationsSettings >( {} );
	const [ inFlightChanges, setInFlightChanges ] = useState< IntegrationPendingChanges >( {} );
	const [ saving, setSaving ] = useState< Record< string, boolean > >( {} );
	const [ toggling, setToggling ] = useState< Record< string, boolean > >( {} );
	const [ activating, setActivating ] = useState< Record< string, boolean > >( {} );
	const [ loading, setLoading ] = useState( true );

	const { addNotice, removeNotice } = useDispatch( WIZARD_STORE_NAMESPACE );

	const addEnabledNotice = useCallback(
		( integrationId: string, enabled: boolean, data: IntegrationsSettings ) => {
			const name = data?.[ integrationId ]?.name || integrationId;
			addNotice( {
				id: `integration-enabled-${ integrationId }`,
				type: 'success',
				message: enabled
					? sprintf( /* translators: %s: integration name. */ __( '%s enabled.', 'newspack-plugin' ), name )
					: sprintf( /* translators: %s: integration name. */ __( '%s disabled.', 'newspack-plugin' ), name ),
			} );
		},
		[ addNotice ]
	);

	// showLoading swaps the whole card grid for a "Loading…" line, which is right
	// on first mount and wrong on a refetch — the cards are already on screen and
	// the card carries its own busy state.
	const fetchSettings = useCallback( ( { showLoading = true }: { showLoading?: boolean } = {} ) => {
		if ( showLoading ) {
			setLoading( true );
		}
		return apiFetch< IntegrationsSettings >( { path: API_PATH } )
			.then( data => {
				setIntegrations( data );
				setInFlightChanges( {} );
			} )
			.finally( () => {
				if ( showLoading ) {
					setLoading( false );
				}
			} );
	}, [] );

	useEffect( () => {
		fetchSettings();
	}, [ fetchSettings ] );

	const handleSave = useCallback(
		( integrationId: string, changes: Record< string, IntegrationFieldValue > ) => {
			if ( ! changes || Object.keys( changes ).length === 0 ) {
				return Promise.resolve();
			}
			setInFlightChanges( prev => ( { ...prev, [ integrationId ]: changes } ) );
			setSaving( prev => ( { ...prev, [ integrationId ]: true } ) );
			// Drop the previous attempt's snackbar so a retry doesn't stack a second
			// notice under the same id.
			removeNotice( `integration-saved-${ integrationId }` );
			return apiFetch< IntegrationsSettings >( {
				path: `${ API_PATH }/${ integrationId }`,
				method: 'POST',
				data: { settings: changes },
			} )
				.then( data => {
					setIntegrations( data );
					setInFlightChanges( prev => {
						const next = { ...prev };
						delete next[ integrationId ];
						return next;
					} );
					addNotice( {
						id: `integration-saved-${ integrationId }`,
						type: 'success',
						message: __( 'Settings saved.', 'newspack-plugin' ),
					} );
				} )
				.catch( error => {
					// Retain inFlightChanges[ integrationId ] as the recovery copy —
					// the server never received the edit. apiFetch already logged the
					// error. Rethrow so ConfigureView keeps its local draft.
					addNotice( {
						id: `integration-saved-${ integrationId }`,
						type: 'error',
						message: __( 'Something went wrong. Please try again.', 'newspack-plugin' ),
					} );
					throw error;
				} )
				.finally( () => {
					setSaving( prev => ( { ...prev, [ integrationId ]: false } ) );
				} );
		},
		[ addNotice, removeNotice ]
	);

	const handleToggleEnabled = useCallback(
		( integrationId: string, enabled: boolean ) => {
			setToggling( prev => ( { ...prev, [ integrationId ]: true } ) );
			apiFetch< IntegrationsSettings >( {
				path: `${ API_PATH }/${ integrationId }/enabled`,
				method: 'POST',
				data: { enabled },
			} )
				.then( data => {
					setIntegrations( data );
					addEnabledNotice( integrationId, enabled, data );
				} )
				.catch( () => {
					// Leave the integration in its previous state; apiFetch already
					// logs the underlying error to the console and the user can retry.
					addNotice( {
						id: `integration-enabled-${ integrationId }`,
						type: 'error',
						message: __( 'Something went wrong. Please try again.', 'newspack-plugin' ),
					} );
				} )
				.finally( () => {
					setToggling( prev => ( { ...prev, [ integrationId ]: false } ) );
				} );
		},
		[ addEnabledNotice, addNotice ]
	);

	const handleSetupAndEnable = useCallback(
		( integrationId: string, settings: Record< string, IntegrationFieldValue > ) =>
			apiFetch< IntegrationsSettings >( {
				path: `${ API_PATH }/${ integrationId }`,
				method: 'POST',
				data: { settings },
			} ).then( () => {
				// Drop only the just-saved keys from the retry buffer, so an unrelated
				// pending edit survives but a stale one can't later overwrite the server.
				setInFlightChanges( prev => {
					const buffered = prev[ integrationId ];
					if ( ! buffered ) {
						return prev;
					}
					const remaining = { ...buffered };
					Object.keys( settings ).forEach( key => delete remaining[ key ] );
					const next = { ...prev };
					if ( Object.keys( remaining ).length ) {
						next[ integrationId ] = remaining;
					} else {
						delete next[ integrationId ];
					}
					return next;
				} );
				return apiFetch< IntegrationsSettings >( {
					path: `${ API_PATH }/${ integrationId }/enabled`,
					method: 'POST',
					data: { enabled: true },
				} ).then( data => {
					// Swap in state only once both steps succeed, so an enable failure
					// keeps the modal's filled fields for a retry.
					setIntegrations( data );
					addEnabledNotice( integrationId, true, data );
					return data;
				} );
			} ),
		[ addEnabledNotice ]
	);

	const handleDiscardChanges = useCallback( ( integrationId: string ) => {
		setInFlightChanges( prev => {
			if ( ! prev[ integrationId ] ) {
				return prev;
			}
			const next = { ...prev };
			delete next[ integrationId ];
			return next;
		} );
	}, [] );

	const handleActivatePlugin = useCallback(
		( pluginSlugs: string | string[] ) => {
			const slugs = ( Array.isArray( pluginSlugs ) ? pluginSlugs : [ pluginSlugs ] ).filter( Boolean );
			if ( ! slugs.length ) {
				return;
			}
			// Set-as-guard: filter out slugs already in flight, then dispatch the
			// activation only for the newly-claimed ones. Using the state setter
			// callback gives us an atomic check-and-claim against concurrent clicks.
			setActivating( prev => {
				const claimed = slugs.filter( slug => ! prev[ slug ] );
				if ( ! claimed.length ) {
					return prev;
				}
				Promise.all( [
					Promise.all(
						claimed.map( slug =>
							apiFetch( {
								path: `/newspack/v1/plugins/${ slug }/activate`,
								method: 'POST',
							} )
						)
					),
					// Hold the busy state for a beat even when activation is
					// near-instant, so the user sees that something happened.
					new Promise( resolve => setTimeout( resolve, MIN_ACTIVATION_BUSY_MS ) ),
				] )
					.then( () => fetchSettings( { showLoading: false } ) )
					.catch( () => {
						// Surface nothing here; failures leave the integration in its
						// previous state and the user can retry. apiFetch already logs
						// the underlying error to the console.
					} )
					.finally( () => {
						setActivating( current => {
							const next = { ...current };
							claimed.forEach( slug => {
								delete next[ slug ];
							} );
							return next;
						} );
					} );
				const next = { ...prev };
				claimed.forEach( slug => {
					next[ slug ] = true;
				} );
				return next;
			} );
		},
		[ fetchSettings ]
	);

	const sharedProps = {
		integrations,
		inFlightChanges,
		saving,
		toggling,
		activating,
		loading,
		onSave: handleSave,
		onDiscardChanges: handleDiscardChanges,
		onToggleEnabled: handleToggleEnabled,
		onActivatePlugin: handleActivatePlugin,
		onSetupAndEnable: handleSetupAndEnable,
	};

	return (
		<Wizard
			headerText={ __( 'Audience Management / Integrations', 'newspack-plugin' ) }
			sections={ [
				{
					path: '/settings',
					exact: true,
					render: SettingsSection,
					props: sharedProps,
					breadcrumbs: INTEGRATIONS_BREADCRUMBS,
					subHeaderText: __(
						'Manage how Newspack syncs reader data with your tools. Connect an integration to start syncing reader activity across your stack.',
						'newspack-plugin'
					),
				},
				{
					path: '/settings/:integrationId/logs/:tab?',
					render: LogsView,
					props: sharedProps,
					isHidden: true,
					fullWidth: true,
					breadcrumbs: INTEGRATIONS_BREADCRUMBS,
					tabbedNavigation: params => getLogsTabs( params, integrations ),
				},
				{
					path: '/settings/:integrationId',
					render: ConfigureView,
					props: sharedProps,
					backNav: '#/settings',
					isHidden: true,
					breadcrumbs: INTEGRATIONS_BREADCRUMBS,
				},
			] }
			ref={ ref }
		/>
	);
};

export default withWizard( forwardRef( AudienceIntegrations ) );
