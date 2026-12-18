/**
 * Warning shown on every Access Control screen while WooCommerce Memberships is
 * active, because Memberships then decides who can read what and published gates
 * restrict nothing. Without it, a gate looks live in the list and the editor.
 */

/**
 * WordPress dependencies.
 */
import { __ } from '@wordpress/i18n';
import { Notice } from '@wordpress/components';

/**
 * Internal dependencies.
 */
import { WizardBanner } from '../../../../../packages/components/src';

export const isGovernedByMemberships = () => Boolean( window.newspackAudienceContentGates?.feeds_governed_by_memberships );

export const MembershipsNotice = () => {
	// Read at render: the value comes from `wp_localize_script()`, which may run
	// after this bundle evaluates.
	if ( ! isGovernedByMemberships() ) {
		return null;
	}
	return (
		<WizardBanner>
			<Notice status="warning" isDismissible={ false } spokenMessage="">
				{ __(
					'WooCommerce Memberships is active on this site, so it controls who can read what. Content gates set up here won’t restrict any content until Memberships is deactivated.',
					'newspack-plugin'
				) }
			</Notice>
		</WizardBanner>
	);
};

/**
 * Wrap a wizard section so it shows the Memberships warning above its content.
 *
 * The notice fills the wizard's banner slot, which only exists inside the Wizard,
 * so it has to render from within a section rather than beside the Wizard.
 *
 * Call at module scope, as with `requireAudienceManagement()`: each call mints a new
 * component type, and a type that changes between renders remounts the section.
 */
export const withMembershipsNotice = < P extends object >( Section: React.ComponentType< P > ) => {
	const WithNotice = ( props: P ) => (
		<>
			<MembershipsNotice />
			<Section { ...props } />
		</>
	);
	WithNotice.displayName = `WithMembershipsNotice(${ Section.displayName || Section.name || 'Section' })`;
	return WithNotice;
};
