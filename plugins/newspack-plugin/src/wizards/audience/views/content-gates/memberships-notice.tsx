/**
 * Warning shown on every screen that edits content gates while WooCommerce
 * Memberships is active. Memberships then decides who can read what, and a
 * published gate applies only where a block is set to follow it. Without the
 * warning, a gate looks live in the list and the editor.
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

// Read at render rather than at module scope, so a test can set the value per case.
export const isMembershipsActive = () => Boolean( window.newspackAudienceContentGates?.memberships_active );

export const MembershipsNotice = () => {
	if ( ! isMembershipsActive() ) {
		return null;
	}
	return (
		<WizardBanner>
			<Notice status="warning" isDismissible={ false } spokenMessage="" className="newspack-wizard__memberships-notice">
				{ __(
					'WooCommerce Memberships is active on this site, so it controls who can read what. Until Memberships is deactivated, gates set up here only apply to blocks set to follow a gate in the editor.',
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
