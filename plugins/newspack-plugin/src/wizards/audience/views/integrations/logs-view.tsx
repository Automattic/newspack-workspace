/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useEffect } from '@wordpress/element';
import { useDispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { WIZARD_STORE_NAMESPACE } from '../../../../../packages/components/src/wizard/store';
import Router from '../../../../../packages/components/src/proxied-imports/router';
import { SyncActivity } from './sync-activity';
import { ScheduledActions } from './scheduled-actions';
import { Webhooks } from './webhooks';
import { hasSettingsPage } from './settings-field';
import type { IntegrationsSettings } from './constants';
import './style.scss';

const { Redirect } = Router;

const SCHEDULED_ACTIONS_TAB = 'scheduled-actions';
export const WEBHOOKS_TAB = 'webhooks';

type LogsRouteMatch = { params?: { integrationId?: string; tab?: string } };

/**
 * The Logs tabs of an integration, for the wizard's tabbed navigation. Sync
 * Activity comes first, on the bare Logs route, because it answers what a
 * publisher comes here for: what was sent for a reader, and whether it arrived.
 * Webhooks is the other direction, what the platform sent here, and shows only
 * for an integration that has endpoints; their URLs are on its settings page.
 * The scheduled actions are the machinery behind both.
 *
 * @param params               Route params.
 * @param params.integrationId The integration ID.
 * @param integrations         Integrations keyed by ID.
 * @return Tabbed navigation items.
 */
export const getLogsTabs = ( { integrationId }: Record< string, string | undefined >, integrations: IntegrationsSettings = {} ) => [
	{
		label: __( 'Sync Activity', 'newspack-plugin' ),
		path: `/settings/${ integrationId }/logs`,
		exact: true,
	},
	...( integrationId && integrations[ integrationId ]?.webhooks?.length
		? [
				{
					label: __( 'Webhooks', 'newspack-plugin' ),
					path: `/settings/${ integrationId }/logs/${ WEBHOOKS_TAB }`,
					exact: true,
				},
		  ]
		: [] ),
	{
		label: __( 'Scheduled Actions', 'newspack-plugin' ),
		path: `/settings/${ integrationId }/logs/${ SCHEDULED_ACTIONS_TAB }`,
		exact: true,
	},
];

/**
 * The Logs page of an integration: the content of whichever tab the route names.
 *
 * @param props              Props.
 * @param props.integrations Integrations keyed by ID.
 * @param props.match        The router match, carrying `integrationId` and `tab`.
 */
export const LogsView = ( { integrations, match }: { integrations: IntegrationsSettings; match?: LogsRouteMatch } ) => {
	const integrationId = match?.params?.integrationId;
	const tab = match?.params?.tab;
	const integration = integrationId ? integrations[ integrationId ] : null;
	const { setHeaderData } = useDispatch( WIZARD_STORE_NAMESPACE );

	useEffect( () => {
		if ( integration ) {
			// The name links to the integration's settings page, unless it has none.
			const integrationCrumb = hasSettingsPage( integration )
				? { label: integration.name, url: `#/settings/${ integrationId }` }
				: { label: integration.name };
			setHeaderData( {
				sectionName: [ integrationCrumb, { label: __( 'Logs', 'newspack-plugin' ) } ],
			} );
		}
	}, [ integration, integrationId, setHeaderData ] );

	if ( ! integrationId || ! integration ) {
		return null;
	}

	const endpoints = integration.webhooks || [];
	if ( WEBHOOKS_TAB === tab && endpoints.length ) {
		return <Webhooks integrationId={ integrationId } endpoints={ endpoints } />;
	}

	if ( tab && SCHEDULED_ACTIONS_TAB !== tab ) {
		return <Redirect to={ `/settings/${ integrationId }/logs` } />;
	}

	return SCHEDULED_ACTIONS_TAB === tab ? <ScheduledActions integrationId={ integrationId } /> : <SyncActivity integrationId={ integrationId } />;
};
