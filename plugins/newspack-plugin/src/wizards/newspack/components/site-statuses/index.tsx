/**
 * Newspack - Dashboard, Site Actions
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import SiteStatus from './site-status';
import { Grid, SectionHeader } from '../../../../../packages/components/src';
import './index.scss';

const {
	newspackDashboard: { siteStatuses },
} = window;

/**
 * Pairs a status with the check that reads its endpoint's response.
 *
 * @param status The status, as localized from PHP.
 * @param check  Whether the endpoint's response shows the feature working.
 * @return The status with its check attached.
 */
const withCheck = < R, >( status: Status, check: ( response: R ) => boolean ): Status => ( {
	...status,
	// The response is parsed JSON; `R` names the shape this status's endpoint returns.
	then: response => check( response as R ),
} );

const actions: Statuses = {
	readerActivation: withCheck( siteStatuses.readerActivation, ( { config }: { config?: { enabled?: boolean } } ) => Boolean( config?.enabled ) ),
	googleAnalytics: withCheck( siteStatuses.googleAnalytics, ( { propertyID = '' }: { propertyID?: string } ) => propertyID !== '' ),
	googleAdManager: withCheck(
		siteStatuses.googleAdManager,
		( { services: { google_ad_manager } }: { services: { google_ad_manager: { available: boolean; enabled: string } } } ) =>
			google_ad_manager.available && google_ad_manager.enabled === '1'
	),
};

const SiteStatuses = () => {
	return (
		<div className="newspack-dashboard__section">
			<SectionHeader heading={ 3 } title={ __( 'Site status', 'newspack-plugin' ) } />
			<Grid columns={ 3 } gutter={ 16 }>
				{ Object.keys( actions ).map( id => {
					return <SiteStatus key={ id } { ...actions[ id ] } />;
				} ) }
			</Grid>
		</div>
	);
};

export default SiteStatuses;
