/**
 * Premium newsletters management screen.
 */

import '../../../../shared/js/public-path';

/**
 * WordPress dependencies.
 */
import { __ } from '@wordpress/i18n';
import { useDispatch } from '@wordpress/data';
import { forwardRef } from '@wordpress/element';

/**
 * Internal dependencies.
 */
import { Wizard, withWizard } from '../../../../../packages/components/src';
import type { WithWizardInjectedProps } from '../../../../../packages/components/src/with-wizard';
import { WIZARD_STORE_NAMESPACE } from '../../../../../packages/components/src/wizard/store';
import { PREMIUM_NEWSLETTERS_WIZARD_SLUG, BASE_HEADER_TEXT } from './consts';
import PremiumNewslettersList from './premium-newsletters-list';
import Edit from '../../../audience/views/content-gates/edit';
import { redirectWithoutAudienceManagement, requireAudienceManagement } from '../../../audience/components/audience-management-required';
import { withMembershipsNotice } from '../../../audience/views/content-gates/memberships-notice';

// Premium Newsletters localizes into the content-gates bag, which it shares with
// the Access Control screen.
const getConfig = () => window.newspackAudienceContentGates;

const REQUIRES_AUDIENCE_MANAGEMENT = {
	description: __( 'Premium newsletters need accounts, sign-in, and account emails. Audience Management provides them.', 'newspack-plugin' ),
	getConfig,
};

const ROOT = [ { label: __( 'Newsletters', 'newspack-plugin' ) } ];
const PREMIUM_BREADCRUMBS = [ ...ROOT, { label: __( 'Premium Newsletters', 'newspack-plugin' ) } ];

// Wrapped at module scope so each section keeps a stable component type across
// renders. Only the landing route renders the prerequisite state; the editor
// redirects to it.
const GATES_ROUTE = '/content-gates';
// Premium newsletter gates can't be picked by a block, so under Memberships they apply nowhere.
const MEMBERSHIPS_MESSAGE = __(
	'WooCommerce Memberships is active on this site, so it controls who can read what. Premium newsletter gates won’t take effect until Memberships is deactivated.',
	'newspack-plugin'
);
const GuardedPremiumNewslettersList = requireAudienceManagement(
	withMembershipsNotice( PremiumNewslettersList, MEMBERSHIPS_MESSAGE ),
	REQUIRES_AUDIENCE_MANAGEMENT
);
const GuardedEdit = redirectWithoutAudienceManagement( withMembershipsNotice( Edit, MEMBERSHIPS_MESSAGE ), GATES_ROUTE, getConfig );

const PremiumNewsletters = ( props: Partial< WithWizardInjectedProps >, ref: React.ForwardedRef< HTMLDivElement > ) => {
	const { updateWizardSettings } = useDispatch( WIZARD_STORE_NAMESPACE );
	const updateGatesData = ( gates: NonNullable< ContentGatesWizardData[ 'gates' ] > ) => {
		updateWizardSettings( {
			slug: PREMIUM_NEWSLETTERS_WIZARD_SLUG,
			path: [ 'gates' ],
			value: gates,
		} );
	};

	return (
		<Wizard
			apiSlug={ PREMIUM_NEWSLETTERS_WIZARD_SLUG }
			headerText={ BASE_HEADER_TEXT }
			ref={ ref }
			sharedProps={ { updateGatesData } }
			sections={ [
				{
					path: '/content-gates',
					render: GuardedPremiumNewslettersList,
					breadcrumbs: PREMIUM_BREADCRUMBS,
				},
				{
					path: '/edit/:id/:type?',
					render: GuardedEdit,
					isHidden: true,
					exact: true,
					breadcrumbs: PREMIUM_BREADCRUMBS,
					props: {
						isNewsletter: true,
						slug: PREMIUM_NEWSLETTERS_WIZARD_SLUG,
					},
				},
			] }
		/>
	);
};

export default withWizard( forwardRef( PremiumNewsletters ) );
